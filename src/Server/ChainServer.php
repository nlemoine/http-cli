<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;
use ReflectionClass;

/**
 * Takes the first server that is available, in the order of a list, and gives it all the requests.
 *
 * It chooses once, at the first request: two requests could get two versions of PHP otherwise, or other sessions. When the
 * request fails, no other server gets it: the script may have run.
 *
 * Its constructor and isAvailable() are public API, its other methods are internal.
 */
final class ChainServer implements ServerInterface
{
    /**
     * @var non-empty-array<ServerInterface>
     */
    private array $servers;

    /**
     * Null before the first request
     */
    private ?ServerInterface $chosenServer = null;

    /**
     * @param array<ServerInterface> $servers The one that you prefer first. BuiltInServer is available nearly everywhere,
     *                                        so nothing is of use after it.
     * @throws InvalidArgumentException
     */
    public function __construct(array $servers)
    {
        if ($servers === []) {
            throw new InvalidArgumentException('ChainServer needs at least one server.');
        }

        foreach ($servers as $server) {
            if (! $server instanceof ServerInterface) {
                throw new InvalidArgumentException(sprintf('ChainServer needs a list of servers, not one of "%s".', get_debug_type($server)));
            }
        }

        $this->servers = $servers;
    }

    /**
     * A clone has its own servers, with the same parameters.
     */
    public function __clone()
    {
        $this->servers = array_map(static fn (ServerInterface $server): ServerInterface => clone $server, $this->servers);
        $this->chosenServer = null;
    }

    /**
     * Whether the chosen server is available, or one of the list when none is chosen yet.
     */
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
    public function checkAvailability(): void
    {
        if ($this->chosenServer === null) {
            $this->findServer();
        } else {
            $this->chosenServer->checkAvailability();
        }
    }

    /**
     * @internal
     *
     * @throws ConnectException When no server is available
     */
    public function supportsSession(): bool
    {
        return $this->getServer()->supportsSession();
    }

    /**
     * @internal
     */
    public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        return $this->getServer()->start($request, $script, $documentRoot, $serverParams, $options, $maxHostConnections);
    }

    /**
     * @internal
     */
    public function select(float $timeout): void
    {
        $this->chosenServer?->select($timeout);
    }

    /**
     * @internal
     */
    public function stop(Connection $connection): void
    {
        $this->chosenServer?->stop($connection);
    }

    private function getServer(): ServerInterface
    {
        return $this->chosenServer ??= $this->findServer();
    }

    /**
     * @throws ConnectException
     */
    private function findServer(): ServerInterface
    {
        $message = 'No server is available.';

        foreach ($this->servers as $server) {
            try {
                $server->checkAvailability();

                return $server;
            } catch (ConnectException $e) {
                $message .= sprintf("\n%s: %s", (new ReflectionClass($server))->getShortName(), $e->getMessage());
            }
        }

        throw new ConnectException($message);
    }
}
