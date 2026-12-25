<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\DocumentRoot\ScriptResolver;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\Connection;
use n5s\HttpCli\Server\PhpCgiServer;
use n5s\HttpCli\Server\ServerInterface;
use n5s\HttpCli\Server\ServerParams;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

abstract class AbstractServerTestCase extends AbstractHttpCliTestCase
{
    /**
     * @param class-string<BuiltInServer|PhpCgiServer> $class
     * @param list<string> $phpOptions
     * @param array<string, string|false> $env
     * @param int ...$arguments The ones that only this server has, by name
     */
    protected static function createServerOf(string $class, array $phpOptions = [], array $env = [], int ...$arguments): ServerInterface
    {
        return new $class(self::getExecutable($class), $phpOptions, $env, ...$arguments);
    }

    /**
     * @param class-string<ServerInterface> $class
     */
    protected static function getExecutable(string $class): string
    {
        if ($class === BuiltInServer::class) {
            return PHP_BINARY;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('PhpCgiServer does not work on Windows');
        }

        $executable = dirname(PHP_BINARY) . '/' . preg_replace('/^php/', 'php-cgi', basename(PHP_BINARY));

        if (! is_executable($executable)) {
            $message = $executable . ' is not installed';
            // It would be skipped there for ever, without anybody to see it
            getenv('CI') === false ? self::markTestSkipped($message) : self::fail($message);
        }

        return $executable;
    }

    protected function getDocumentRoot(): string
    {
        return $this->testDocumentRoot;
    }

    protected function start(ServerInterface $server, Request $request, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        $resolver = new ScriptResolver($this->getDocumentRoot(), 'index.php');
        $script = $resolver->resolvePath(Url::parse($request->url)->path) ?? $resolver->resolveFile();

        return $server->start($request, $script, $this->getDocumentRoot(), ServerParams::fromRequest($request, $script, $this->getDocumentRoot()), $options, $maxHostConnections);
    }

    protected function wait(ServerInterface $server, Connection ...$connections): void
    {
        foreach ($connections as $connection) {
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
        }
    }

    protected function send(ServerInterface $server, Request $request, TransferOptions $options = new TransferOptions()): Connection
    {
        $connection = $this->start($server, $request, $options);
        $this->wait($server, $connection);

        return $connection;
    }

    protected function createUpload(): Request
    {
        return new Request(
            'POST',
            '/',
            [['Content-Type', 'multipart/form-data; boundary=B']],
            "--B\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\n\r\ncontents\r\n--B--\r\n"
        );
    }

    /**
     * Run code that uses a server in a process of its own.
     *
     * @param class-string<ServerInterface> $class
     * @param array<string, string> $environment
     * @param list<string> $phpOptions
     * @param array<string, string> $env The one that is given to the server
     * @param int ...$arguments The ones that only this server has, by name
     */
    protected function runCallerOf(string $class, string $code, array $environment = [], array $phpOptions = [], array $env = [], int ...$arguments): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'display_errors=0', ...$phpOptions, '-r', sprintf(
            'require %s; $server = new %s(%s, [], %s, ...%s); $script = new n5s\HttpCli\DocumentRoot\Script(realpath($argv[1] . "/index.php"), "/index.php"); %s',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            $class,
            var_export(self::getExecutable($class), true),
            var_export($env, true),
            var_export($arguments, true),
            $code
        ), $this->testDocumentRoot], $this->tempDir, $environment);

        try {
            $process->run();
        } catch (ProcessSignaledException) {
            // It can kill itself
        }

        return $process;
    }

    protected function assertTimeout(Connection $connection, bool $isIdle): void
    {
        try {
            $connection->getContent();
            $this->fail('The request has reached its limit');
        } catch (TimeoutException $e) {
            $this->assertSame($isIdle, $e->isIdle());
        }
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
