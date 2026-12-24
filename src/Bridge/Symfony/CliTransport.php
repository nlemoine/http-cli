<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Symfony;

use Closure;
use Generator;
use InvalidArgumentException as BaseInvalidArgumentException;
use n5s\HttpCli\Client;
use n5s\HttpCli\Request\Request;
use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClientTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use WeakMap;
use WeakReference;

/**
 * Runs the requests of every CliClient, and gives their responses once they are complete. MockHttpClient makes the
 * responses, but knows nothing of waiting: this is what is added here.
 *
 * @internal
 */
final class CliTransport implements HttpClientInterface
{
    use HttpClientTrait;

    /**
     * What each response of MockHttpClient waits for. Only the response holds it, so that PHP stops with it.
     *
     * @var WeakMap<ResponseInterface, WeakReference<PendingMockResponse>>
     */
    private WeakMap $responses;

    public function __construct()
    {
        $this->responses = new WeakMap();
        register_shutdown_function($this->shutdown(...));
    }

    /**
     * @param array<string, mixed> $options The ones that HttpClientTrait has prepared, and the "client" that runs the script
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        /** @var array{client: Client, headers: list<string>, normalized_headers: array<string, list<string>>, body: string|resource|Closure(int): mixed, timeout: float, max_duration: float, max_redirects: int|float|string, on_progress: (callable(int, int, array<string, mixed>): void)|null} $options */
        $request = self::createRequest($method, $url, $options);
        $pendingResponse = new PendingMockResponse(
            $this,
            $options['client'],
            new RedirectResolver($request, (int) $options['max_redirects']),
            $options['timeout'],
            is_infinite($options['max_duration']) ? 0.0 : $options['max_duration'],
            isDecoded: ! isset($options['normalized_headers']['accept-encoding']),
        );

        // MockHttpClient calls it here already, and once more to cancel a request that it has made fail: the clients of
        // Symfony only call it when the response is read, and its exception comes with the response
        /** @var (callable(int, int, array<string, mixed>): void)|null $onProgress */
        $onProgress = null;
        $response = (new MockHttpClient($pendingResponse, null))->request($method, $url, [
            'on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$onProgress): void {
                [$callback, $onProgress] = [$onProgress, null];

                if ($callback !== null) {
                    $callback($dlNow, $dlSize, $info);
                    $onProgress = $callback;
                }
            },
            // AsyncResponse keeps the body already
            'buffer' => false,
        ]);
        $onProgress = $options['on_progress'];
        $this->responses[$response] = WeakReference::create($pendingResponse);

        return $response;
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return new ResponseStream($this->receive($responses instanceof ResponseInterface ? [$responses] : $responses, $timeout));
    }

    /**
     * Move every request that is not over, whoever waits for its response. The one that a redirect asks for starts here,
     * as soon as the first script is over.
     */
    public function select(float $timeout): void
    {
        $clients = [];
        $pendingResponses = $this->getPendingResponses();

        foreach ($pendingResponses as $pendingResponse) {
            $clients[spl_object_id($pendingResponse->client)] = $pendingResponse;
        }

        // Waiting for a request moves all the ones of its client
        foreach ($clients as $pendingResponse) {
            $pendingResponse->wait($timeout / count($clients));
        }

        foreach ($pendingResponses as $pendingResponse) {
            $pendingResponse->update();
        }
    }

    /**
     * @return list<PendingMockResponse> The ones that are not over
     */
    private function getPendingResponses(): array
    {
        $pendingResponses = [];

        foreach ($this->responses as $reference) {
            $pendingResponse = $reference->get();

            if ($pendingResponse !== null && ! $pendingResponse->isTerminated()) {
                $pendingResponses[] = $pendingResponse;
            }
        }

        return $pendingResponses;
    }

    /**
     * Wait for the responses that nobody has read, as their destructors do: when the current process ends, PHP stops before
     * the destructors run.
     */
    private function shutdown(): void
    {
        if (((error_get_last()['type'] ?? 0) & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)) !== 0) {
            // The destructors don't run after a fatal error
            return;
        }

        do {
            $this->select(0.01);
            $isRunning = false;

            foreach ($this->getPendingResponses() as $pendingResponse) {
                $isRunning = $isRunning || self::getTime() - $pendingResponse->getLastActivityTime() < $pendingResponse->timeout;
            }
        } while ($isRunning);
    }

    /**
     * Give each response when it is complete, and a timeout to the others when none of them receives anything any more.
     *
     * @param iterable<ResponseInterface> $responses
     * @return Generator<ResponseInterface, ChunkInterface>
     */
    private function receive(iterable $responses, ?float $timeout): Generator
    {
        $runningResponses = [];

        foreach ($responses as $response) {
            $runningResponses[spl_object_id($response)] = $response;
        }

        // Symfony writes it this way when it waits for a status: the timeout is then the one of the response
        if ($timeout !== null && ($timeout < 0.0 || (string) $timeout === '-0')) {
            $timeout = abs($timeout) ?: null;
        }

        $lastActivityTime = self::getTime();
        // Without waiting the first time, because the timeout can be 0
        $wait = 0.0;

        while ($runningResponses !== []) {
            $this->select($wait);
            // PendingResponse only returns before that when its own request is over
            $wait = 0.01;
            $maxTimeout = 0.0;
            $waitingClients = [];

            foreach ($runningResponses as $id => $response) {
                $pendingResponse = ($this->responses[$response] ?? null)?->get();

                if ($pendingResponse === null || $pendingResponse->isTerminated()) {
                    unset($runningResponses[$id], $pendingResponse);

                    yield from (new MockHttpClient())->stream($response);

                    $lastActivityTime = self::getTime();
                } else {
                    $lastActivityTime = max($lastActivityTime, $pendingResponse->getLastActivityTime());
                    $maxTimeout = max($maxTimeout, $timeout ?? $pendingResponse->timeout);

                    if ($timeout === null && ! $pendingResponse->isStarted()) {
                        $waitingClients[spl_object_id($pendingResponse->client)] = true;
                    }
                }
            }

            // The time without any output only counts once PHP is started: before that, a response follows the ones that
            // run. A silent script goes on after its timeout as long as somebody holds its response, and would block the
            // ones that wait.
            foreach ($waitingClients === [] ? [] : $this->getPendingResponses() as $pendingResponse) {
                if ($pendingResponse->isStarted() && isset($waitingClients[spl_object_id($pendingResponse->client)])) {
                    $lastActivityTime = max($lastActivityTime, $pendingResponse->getLastActivityTime());
                    $maxTimeout = max($maxTimeout, $pendingResponse->timeout);
                }
            }

            // The caller can keep this generator after a timeout: only the response holds it, so that PHP stops with it
            unset($pendingResponse);

            if (self::getTime() - $lastActivityTime < $maxTimeout) {
                continue;
            }

            foreach ($runningResponses as $id => $response) {
                unset($runningResponses[$id]);

                yield $response => new ErrorChunk(0, sprintf('Idle timeout reached for "%s".', $response->getInfo('url')));
            }
        }
    }

    /**
     * The request with the headers that the clients of Symfony add themselves.
     *
     * @param array{headers: list<string>, normalized_headers: array<string, list<string>>, body: string|resource|Closure(int): mixed, ...} $options
     */
    private static function createRequest(string $method, string $url, array $options): Request
    {
        $body = self::readBody($options['body']);
        $headers = [];

        foreach ($options['headers'] as $header) {
            [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
            $headers[] = [$name, $value];
        }

        if (($body !== '' || $method === 'POST') && ! isset($options['normalized_headers']['content-type'])) {
            $headers[] = ['Content-Type', 'application/x-www-form-urlencoded'];
        }

        if (! isset($options['normalized_headers']['user-agent'])) {
            $headers[] = ['User-Agent', 'Symfony HttpClient (CLI)'];
        }

        if (extension_loaded('zlib') && ! isset($options['normalized_headers']['accept-encoding'])) {
            $headers[] = ['Accept-Encoding', 'gzip'];
        }

        try {
            return new Request($method, $url, $headers, $body);
        } catch (BaseInvalidArgumentException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param string|resource|Closure(int): mixed $body
     */
    private static function readBody(mixed $body): string
    {
        if (is_string($body)) {
            return $body;
        }

        if (! $body instanceof Closure) {
            return (string) stream_get_contents($body);
        }

        $contents = '';

        while (($data = $body(self::$CHUNK_SIZE)) !== '') {
            if (! is_string($data)) {
                throw new TransportException(sprintf('Return value of the "body" option callback must be string, "%s" returned.', get_debug_type($data)));
            }

            $contents .= $data;
        }

        return $contents;
    }

    private static function getTime(): float
    {
        return hrtime(true) / 1e9;
    }
}
