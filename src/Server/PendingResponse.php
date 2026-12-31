<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use LogicException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Server\Connection\Connection;
use Throwable;

/**
 * A response that may not be there yet. PHP is stopped when nobody holds this object any more before the end.
 *
 * A callback of the request that holds it keeps it alive: it needs a WeakReference, or the caller has to call cancel().
 *
 * @internal
 */
final class PendingResponse
{
    /**
     * @param Connection|Response|Throwable $response The last two when the request is over
     * @param ServerInterface|null $server The one of the connection
     */
    private function __construct(
        private Connection|Response|Throwable $response,
        private readonly ?ServerInterface $server = null,
    ) {
    }

    public function __destruct()
    {
        // Nothing would move the request any more: PHP would wait for it until the end of the current process
        $this->cancel();
    }

    public static function fromConnection(Connection $connection, ServerInterface $server): self
    {
        return new self($connection, $server);
    }

    /**
     * Give a response that needed no PHP to the callbacks, as if it had been received.
     */
    public static function fromResponse(Response $response, TransferOptions $options): self
    {
        try {
            if ($options->onHeaders !== null) {
                ($options->onHeaders)($response->getStatusCode(), $response->getHeaders(), $response->getReasonPhrase());
            }

            if ($options->onBody === null || $response->getContent() === '') {
                return new self($response);
            }

            ($options->onBody)($response->getContent());
        } catch (Throwable $e) {
            return new self($e);
        }

        return new self(new Response(
            statusCode: $response->getStatusCode(),
            headers: $response->getHeaders(),
            content: '',
            session: $response->getSession(),
            errorOutput: $response->getErrorOutput(),
            reasonPhrase: $response->getReasonPhrase(),
        ));
    }

    /**
     * Whether the request is over, with a response or without one. It never waits, and moves nothing.
     */
    public function isTerminated(): bool
    {
        return ! $this->response instanceof Connection || $this->response->isClosed();
    }

    /**
     * @return float|null When PHP was started for the request, in seconds on the clock of hrtime(). Null when it waits for
     *                    its turn, and once the response was read.
     */
    public function getStartTime(): ?float
    {
        return $this->response instanceof Connection ? $this->response->getStartTime() : null;
    }

    /**
     * Move every request of the client until this one is over.
     *
     * @param float|null $seconds Seconds to wait at most, 0 to only move what can be. Null to wait for the end.
     * @return bool Whether the request is over
     * @throws LogicException When a callback of this request is running: nothing more comes until it returns
     */
    public function wait(?float $seconds = null): bool
    {
        $end = $seconds === null ? INF : self::getTime() + $seconds;

        while ($this->response instanceof Connection && ! $this->response->isClosed()) {
            if ($this->response->isInCallback()) {
                throw new LogicException('A callback can not wait for a request whose callback is running, such as its own.');
            }

            $remaining = max(0.0, $end - self::getTime());
            $this->server?->select($remaining);

            if ($remaining === 0.0) {
                break;
            }
        }

        return $this->isTerminated();
    }

    /**
     * Wait for the response. Each call gives the same one, or throws the same exception.
     *
     * @throws TransportException When PHP takes too long, gives no valid response or was stopped by cancel()
     * @throws LogicException When a callback of this request is running
     * @throws Throwable What a callback has thrown
     */
    public function getResponse(): Response
    {
        $this->wait();

        if ($this->response instanceof Throwable) {
            throw $this->response;
        }

        if ($this->response instanceof Connection) {
            /** @var array<string, mixed>|null $session */
            $session = $this->response->getSession();
            $this->response = new Response(
                statusCode: $this->response->getStatusCode(),
                headers: $this->response->getHeaders(),
                content: $this->response->getContent(),
                session: $session,
                errorOutput: $this->response->getErrorOutput(),
                reasonPhrase: $this->response->getReasonPhrase(),
            );
        }

        return $this->response;
    }

    /**
     * What PHP and the script wrote to the error output, once the request is over. A request that failed has one too,
     * whatever its exception is.
     */
    public function getErrorOutput(): string
    {
        return $this->response instanceof Throwable ? '' : $this->response->getErrorOutput();
    }

    /**
     * Stop PHP: there will be no response. It does nothing when the request is over.
     */
    public function cancel(): void
    {
        if ($this->response instanceof Connection && ! $this->response->isClosed()) {
            $this->server?->stop($this->response);
        }
    }

    private static function getTime(): float
    {
        return hrtime(true) / 1e9;
    }
}
