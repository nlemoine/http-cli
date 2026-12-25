<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;

/**
 * Runs a script with PHP as a web server does. Several requests can run at the same time.
 *
 * It is the type of the server that a client gets, and isAvailable() is for everybody. The other methods are for the client,
 * and can change in a minor version: choose one of the servers of this library, don't write your own.
 */
interface ServerInterface
{
    /**
     * Whether this machine has what the server needs now. It is quick and runs no script, so it can't tell that a request
     * will work: a pool of PHP-FPM may not have the files of the document root. One that is busy is available.
     */
    public function isAvailable(): bool;

    /**
     * @internal
     *
     * @throws ConnectException With the reason, when isAvailable() is false
     */
    public function checkAvailability(): void;

    /**
     * Whether it can give a session to the script, the one of TransferOptions. There must be none otherwise.
     *
     * @internal
     *
     * @throws ConnectException When it has to choose a server first, and none is available
     */
    public function supportsSession(): bool;

    /**
     * Start PHP for a request, without waiting for it: select() does the rest.
     *
     * When too many requests have a PHP already, this one waits for its turn, and select() starts PHP for it. What goes
     * wrong then comes with its response.
     *
     * @internal
     *
     * @param string $documentRoot Absolute path
     * @param array<string, string|null> $serverParams Entries of $_SERVER, null for one that must not exist
     * @param int $maxHostConnections Requests of this server that can have a PHP at the same time, this one included. The
     *                                ones whose callback runs don't count: it can wait for another request.
     * @throws InvalidArgumentException When PHP would refuse the request
     * @throws TransportException When PHP can't be started
     */
    public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection;

    /**
     * Move every request that is not over, then wait until one of them has something to send or to read.
     *
     * It never throws what makes a request fail: its connection does, when it is asked for the response.
     *
     * Without a call for more than ten seconds, PHP can give up a response that is too large for the buffers of the system.
     * The request then fails.
     *
     * @internal
     *
     * @param float $timeout Seconds to wait at most. It can be less even if nothing happens.
     */
    public function select(float $timeout): void;

    /**
     * Give up a request that is not over.
     *
     * @internal
     */
    public function stop(Connection $connection): void;
}
