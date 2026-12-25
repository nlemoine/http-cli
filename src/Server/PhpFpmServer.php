<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use Throwable;

/**
 * Sends the requests to a pool of PHP-FPM that already runs, over FastCGI. It never starts, stops or configures it.
 *
 * Its constructor is public API, its methods are internal: a user chooses a server for a client, he doesn't write one.
 *
 * Each request has its own connection. When it is given up, the connection is closed, and the pool decides when the script
 * ends.
 *
 * @extends AbstractServer<FastCgiConnection>
 */
final class PhpFpmServer extends AbstractServer
{
    /**
     * As for stream_socket_client()
     */
    private readonly string $address;

    /**
     * @param string $address The value of the "listen" directive of the pool: the absolute path of a socket, with "unix:"
     *                        in front or not, a host and a port (127.0.0.1:9000, [::1]:9000), or a port of 127.0.0.1.
     * @throws InvalidArgumentException
     */
    public function __construct(string $address)
    {
        if (preg_match('#^(?:unix:)?/*(/[^\0]+)$#D', $address, $matches) === 1) {
            if (strlen($matches[1]) > FastCgiConnection::MAX_SOCKET_PATH_LENGTH) {
                throw new InvalidArgumentException(sprintf('The path of the socket is too long, %d bytes instead of %d: "%s".', strlen($matches[1]), FastCgiConnection::MAX_SOCKET_PATH_LENGTH, $matches[1]));
            }

            $this->address = 'unix://' . $matches[1];
        } elseif (preg_match('/^(?:([\w.-]+|\[[\da-f:.]+]):)?(\d{1,5})$/Di', $address, $matches) === 1 && $matches[2] > 0 && $matches[2] <= 65535) {
            $this->address = 'tcp://' . ($matches[1] === '' ? '127.0.0.1' : $matches[1]) . ':' . $matches[2];
        } else {
            throw new InvalidArgumentException(sprintf('"%s" is not the address of a PHP-FPM pool. Give the value of its "listen" directive: the absolute path of a socket, a host and a port, or a port.', $address));
        }
    }

    /**
     * PHP would need a setting for it, that PHP-FPM keeps for the next requests of the worker: the ones of the real site.
     *
     * @internal
     */
    public function supportsSession(): bool
    {
        return false;
    }

    /**
     * @internal
     */
    public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        $params = ServerParams::toCgi($request, $script, $documentRoot, $serverParams);
        // With cgi.fix_pathinfo=0, PHP runs this file instead of the script
        unset($params['PATH_TRANSLATED']);

        return $this->add(new FastCgiConnection($request, $params, $options), $maxHostConnections);
    }

    protected function open(Connection $connection): void
    {
        $connection->open($this->address, mustListen: true);
    }

    protected function transfer(Connection $connection): bool
    {
        $connection->write();
        $connection->read();

        // A callback has given up the request
        if ($connection->isClosed()) {
            return false;
        }

        if ($connection->isResponseSent()) {
            $connection->finish();

            return true;
        }

        if ($connection->isEnded()) {
            $connection->interrupt();

            return true;
        }

        $connection->checkTimeout();

        return false;
    }

    protected function release(Connection $connection, ?Throwable $exception): void
    {
        $connection->shutdown();
        $connection->close($connection->getStderr(), exception: $exception);
    }
}
