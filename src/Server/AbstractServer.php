<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use BadMethodCallException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\Process\ServerProcess;
use Throwable;

/**
 * Gives a PHP to each request, in the order of their turns, and moves the requests together. A child class knows where
 * this PHP comes from, and when a response is over.
 *
 * @template TConnection of Connection
 *
 * @internal
 */
abstract class AbstractServer implements ServerInterface
{
    /**
     * What it takes to talk to PHP and to wait for it. Some hosts disable them.
     */
    private const array FUNCTIONS = ['stream_socket_client', 'stream_select', 'set_error_handler', 'restore_error_handler'];

    /**
     * @var array<int, array{connection: TConnection, maxHostConnections: int, callerId: int|false}>
     *      Requests that are not over, by ID of their connection and in the order of their turns. The ones that have a PHP
     *      come first, then the ones that wait. The caller is the process that has started the request.
     */
    private array $requests = [];

    /**
     * Whether the current process ends. The destructors of the application can still send requests.
     */
    private bool $isShutDown = false;

    public function __destruct()
    {
        $this->shutdown();
    }

    /**
     * A clone has the same parameters, but not the requests of the original.
     */
    public function __clone()
    {
        $this->requests = [];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new BadMethodCallException('Cannot serialize ' . static::class);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new BadMethodCallException('Cannot unserialize ' . static::class);
    }

    public function isAvailable(): bool
    {
        try {
            $this->checkAvailability();
        } catch (ConnectException) {
            return false;
        }

        return true;
    }

    /**
     * @internal
     */
    public function select(float $timeout): void
    {
        $read = $write = [];
        $isBusy = false;

        foreach ($this->getStartedIds() as $id) {
            $this->update($id);
        }

        while (($id = $this->getNextId()) !== null) {
            // It ends the requests of another process, of which this one is a copy: they must not run twice
            $this->update($id);

            if (! isset($this->requests[$id])) {
                continue;
            }

            try {
                $this->begin($id);
            } catch (Throwable $e) {
                $this->close($id, $e);
            }
        }

        // Only now: a callback can start and end other requests
        foreach ($this->getStartedIds() as $id) {
            $connection = $this->requests[$id]['connection'];

            if ($connection->isInCallback()) {
                continue;
            }

            $socket = $connection->getSocket();
            $isBusy = $isBusy || $this->isBusy($connection);

            if ($socket === null || $connection->isEnded()) {
                continue;
            }

            $read[$id] = $socket;

            if ($connection->isSending()) {
                $write[$id] = $socket;
            }
        }

        $wait = (int) (1e6 * min(max($timeout, 0.0), $isBusy ? 0.001 : 0.01));

        if ($read === []) {
            if ($this->requests !== []) {
                self::pause($wait);
            }

            return;
        }

        $except = null;

        // Silenced: a signal received by the current process interrupts it. It also fails, and at once, when a socket has a
        // number above FD_SETSIZE: the current process has more than a thousand open files.
        if (@stream_select($read, $write, $except, 0, $wait) === false) {
            self::pause($wait);
        }
    }

    /**
     * @internal
     */
    public function stop(Connection $connection): void
    {
        $id = spl_object_id($connection);

        // Not the one of another process, of which this one is a copy
        if (isset($this->requests[$id]) && $this->requests[$id]['callerId'] === ServerProcess::getCallerId()) {
            $this->close($id, new TransportException('The request was canceled.'));
        }
    }

    /**
     * To call before anything else: PHP would stop with an error in the middle of a request.
     *
     * @param string ...$functions The ones that this server needs too
     * @throws ConnectException
     */
    protected static function checkFunctions(string ...$functions): void
    {
        foreach ([...$functions, ...self::FUNCTIONS] as $function) {
            if (! function_exists($function)) {
                throw new ConnectException(sprintf('The server needs the function %s(), which is disabled.', $function));
            }
        }
    }

    /**
     * Give a PHP to a request that has its turn. The connection can open later.
     *
     * @param TConnection $connection
     * @throws TransportException
     */
    abstract protected function open(Connection $connection): void;

    /**
     * Send and receive what can be.
     *
     * @param TConnection $connection
     * @return bool Whether the request is over, with a response
     * @throws Throwable What makes the request fail. The callbacks can throw anything.
     */
    abstract protected function transfer(Connection $connection): bool;

    /**
     * Take the PHP of a request back, and give the result to its connection.
     *
     * @param TConnection $connection
     */
    abstract protected function release(Connection $connection, ?Throwable $exception): void;

    /**
     * Start a request, or make it wait for its turn.
     *
     * @param TConnection $connection
     * @return TConnection
     * @throws TransportException
     */
    protected function add(Connection $connection, int $maxHostConnections): Connection
    {
        $id = spl_object_id($connection);
        $this->requests[$id] = [
            'connection' => $connection,
            'maxHostConnections' => $maxHostConnections,
            'callerId' => ServerProcess::getCallerId(),
        ];

        if ($this->getNextId() === $id) {
            try {
                $this->begin($id);
            } catch (Throwable $e) {
                $this->close($id, $e);

                throw $e;
            }
        }

        return $connection;
    }

    /**
     * Whether something else than the socket can move the request, which has to be looked at more often then.
     *
     * @param TConnection $connection
     */
    protected function isBusy(Connection $connection): bool
    {
        return $connection->getSocket() === null || $connection->isEnded();
    }

    /**
     * The requests that have a PHP, without the ones whose callback runs.
     */
    protected function countRunningRequests(): int
    {
        return count(array_filter($this->getStartedIds(), fn (int $id): bool => ! $this->requests[$id]['connection']->isInCallback()));
    }

    /**
     * Leave nothing behind.
     */
    protected function shutdown(): void
    {
        $this->isShutDown = true;

        foreach ($this->requests as ['connection' => $connection]) {
            $this->stop($connection);
        }
    }

    /**
     * The requests that have a PHP, without looking at the ones that wait: they can be many.
     *
     * @return list<int>
     */
    private function getStartedIds(): array
    {
        $ids = [];

        foreach ($this->requests as $id => ['connection' => $connection]) {
            if ($connection->getStartTime() === null) {
                break;
            }

            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * The first request that waits for its turn, null when there is none or when it still has to wait.
     */
    private function getNextId(): ?int
    {
        $count = 0;

        foreach ($this->requests as $id => ['connection' => $connection, 'maxHostConnections' => $maxHostConnections]) {
            if ($connection->getStartTime() === null) {
                return $count < $maxHostConnections ? $id : null;
            }

            // Its callback can wait for the next request, which would never have its turn
            if (! $connection->isInCallback()) {
                $count++;
            }
        }

        return null;
    }

    /**
     * @throws TransportException
     */
    private function begin(int $id): void
    {
        $connection = $this->requests[$id]['connection'];
        $connection->startTimer();
        $this->open($connection);

        // Not when the caller waits for the response, which can be later: PHP can already work
        $connection->write();
    }

    private function update(int $id): void
    {
        // A callback of another request may have ended this one
        if (! isset($this->requests[$id])) {
            return;
        }

        ['connection' => $connection, 'callerId' => $callerId] = $this->requests[$id];

        // Its callback is using the server: this one goes on when it returns
        if ($connection->isInCallback()) {
            return;
        }

        if ($callerId !== ServerProcess::getCallerId()) {
            // This process is a copy of the one that waits for the response, and would take it
            unset($this->requests[$id]);
            $connection->close(exception: new TransportException('The request belongs to the process that has started it.'));

            return;
        }

        if ($connection->getStartTime() === null) {
            // It waits for its turn
            return;
        }

        try {
            if ($this->transfer($connection)) {
                $this->close($id);
            }
        } catch (Throwable $e) {
            if ($connection->isClosed()) {
                // The callback has given up the request, then thrown
                $connection->close($connection->getErrorOutput(), exception: $e);
            }

            $this->close($id, $e);
        }
    }

    /**
     * Some hosts disable this function. The processor is used while it waits then, but the request ends as well.
     */
    private static function pause(int $microseconds): void
    {
        if (function_exists('usleep')) {
            usleep($microseconds);
        }
    }

    private function close(int $id, ?Throwable $exception = null): void
    {
        if (! isset($this->requests[$id])) {
            return;
        }

        $connection = $this->requests[$id]['connection'];
        unset($this->requests[$id]);

        try {
            $this->release($connection, $exception);
        } catch (Throwable $e) {
            // The server has forgotten the request, and its limits: without this, whoever waits for it would never stop
            $connection->close($connection->getErrorOutput(), exception: $exception ?? $e);

            if ($exception !== null) {
                // The request has its own one already. This one can come from the caller: the handlers of its signals run
                // here too.
                throw $e;
            }
        } finally {
            if ($this->isShutDown && $this->requests === []) {
                $this->shutdown();
            }
        }
    }
}
