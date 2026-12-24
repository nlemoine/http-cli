<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\DocumentRoot\ScriptResolver;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\Connection;
use n5s\HttpCli\Server\ServerParams;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;

abstract class AbstractServerTestCase extends AbstractHttpCliTestCase
{
    /**
     * @param list<string> $phpOptions
     * @param array<string, string|false> $environment
     */
    protected function createServer(array $phpOptions = [], array $environment = []): BuiltInServer
    {
        return new BuiltInServer(PHP_BINARY, $phpOptions, $environment);
    }

    protected function getDocumentRoot(): string
    {
        return $this->testDocumentRoot;
    }

    protected function start(BuiltInServer $server, Request $request, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        $resolver = new ScriptResolver($this->getDocumentRoot(), 'index.php');
        $script = $resolver->resolvePath(Url::parse($request->url)->path) ?? $resolver->resolveFile();

        return $server->start($request, $script, $this->getDocumentRoot(), ServerParams::fromRequest($request, $script, $this->getDocumentRoot()), $options, $maxHostConnections);
    }

    protected function wait(BuiltInServer $server, Connection ...$connections): void
    {
        foreach ($connections as $connection) {
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
        }
    }

    protected function send(BuiltInServer $server, Request $request, TransferOptions $options = new TransferOptions()): Connection
    {
        $connection = $this->start($server, $request, $options);
        $this->wait($server, $connection);

        return $connection;
    }

    /**
     * Puts the accepted differences of a request in its recorded result.
     *
     * @param array<string, mixed> $recorded
     * @param array<string, list<array{reason: string, values: array<string, mixed>, before?: int, since?: int}>> $differences
     * @return array<string, mixed>
     */
    protected static function applyDifferences(array $recorded, array $differences, string $name): array
    {
        foreach ([...$differences['*'] ?? [], ...$differences[$name] ?? []] as $difference) {
            if (PHP_VERSION_ID < ($difference['since'] ?? 0) || PHP_VERSION_ID >= ($difference['before'] ?? PHP_INT_MAX)) {
                continue;
            }

            foreach ($difference['values'] as $path => $value) {
                [$group, $key] = [...explode('/', $path, 2), null];

                if ($key === null && $value === null) {
                    unset($recorded[$group]);
                } elseif ($key === null) {
                    $recorded[$group] = $value;
                } elseif ($value === null) {
                    unset($recorded[$group][$key]);
                } else {
                    $recorded[$group][$key] = $value;
                    ksort($recorded[$group]);
                }
            }
        }

        return $recorded;
    }
}
