<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Guzzle;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use n5s\HttpCli\Client;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * A handler of Guzzle that runs the scripts of a client. It works like CurlMultiHandler: waiting for one promise moves
 * the requests of all of them.
 */
final class CliHandler
{
    /**
     * Seconds during which PHP is waited for before looking at the other requests again
     */
    private const float SELECT_TIMEOUT = 0.01;

    /**
     * The requests that are not over, by the ID of their transfer
     *
     * @var array<int, array{Transfer, Promise}>
     */
    private array $transfers = [];

    /**
     * When to start the ones that are not started
     *
     * @var array<int, float>
     */
    private array $startTimes = [];

    public function __construct(
        private readonly Client $httpCliClient,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @throws RequestException When there is no such version of the protocol
     */
    public function __invoke(RequestInterface $request, array $options = []): PromiseInterface
    {
        $protocolVersion = $request->getProtocolVersion();

        // PHP answers in HTTP/1.1 to all of them, as cURL does when the server has nothing later
        if (! in_array($protocolVersion, ['1.0', '1.1', '2', '2.0', '3', '3.0'], true)) {
            // Not a network failure: a retry would give the same
            throw new RequestException(sprintf('HTTP/%s is not supported by the CLI handler.', $protocolVersion), $request);
        }

        $transfer = new Transfer($request, $options);
        $id = spl_object_id($transfer);
        $promise = new Promise(
            fn () => $this->wait($transfer),
            fn () => $this->cancel($transfer),
        );
        $this->transfers[$id] = [$transfer, $promise];
        // Not started here: the callbacks of a static file are called at once, before the caller has the promise
        $this->startTimes[$id] = self::getTime() + (float) ($options[RequestOptions::DELAY] ?? 0) / 1000;

        return $promise;
    }

    private function wait(Transfer $transfer): void
    {
        if ($transfer->isInCallback()) {
            $this->cancel($transfer);

            throw new RequestException('A callback can not wait for a request whose callback is running, such as its own.', $transfer->request);
        }

        while (isset($this->transfers[spl_object_id($transfer)])) {
            $this->tick();
        }
    }

    private function cancel(Transfer $transfer): void
    {
        $id = spl_object_id($transfer);
        unset($this->transfers[$id], $this->startTimes[$id]);
        $transfer->cancel();
    }

    /**
     * Start and move all the requests, and settle the promises of the ones that are over: what comes after them, such as a
     * redirect, doesn't have to wait for its turn.
     */
    private function tick(): void
    {
        foreach ($this->startTimes as $id => $time) {
            // A callback of another request may have started or canceled this one
            if (isset($this->startTimes[$id]) && self::getTime() >= $time) {
                unset($this->startTimes[$id]);
                $this->transfers[$id][0]->start($this->httpCliClient);
            }
        }

        $isMoved = false;

        foreach ($this->transfers as [$transfer]) {
            // One is enough, they have the same client
            if ($isMoved = $transfer->wait(self::SELECT_TIMEOUT)) {
                break;
            }
        }

        foreach ($this->transfers as $id => [$transfer, $promise]) {
            // The callback of another one may have settled or canceled it
            if (isset($this->transfers[$id]) && $transfer->isTerminated()) {
                unset($this->transfers[$id]);
                self::settle($promise, $transfer);
                $isMoved = true;
            }
        }

        P\Utils::queue()->run();

        // Not when a request is over before it starts: it can be because this function is disabled
        if (! $isMoved) {
            usleep((int) (1e6 * self::SELECT_TIMEOUT));
        }
    }

    private static function settle(Promise $promise, Transfer $transfer): void
    {
        try {
            $result = $transfer->getResponse();
        } catch (Throwable $e) {
            $result = P\Create::rejectionFor($e);
        }

        // Not when the on_stats callback has canceled it
        if ($promise->getState() === PromiseInterface::PENDING) {
            $promise->resolve($result);
        }
    }

    private static function getTime(): float
    {
        return hrtime(true) / 1e9;
    }
}
