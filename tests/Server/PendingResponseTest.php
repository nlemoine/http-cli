<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use Closure;
use LogicException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\Connection\HttpConnection;
use n5s\HttpCli\Server\PendingResponse;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Without PHP: the server of these tests does what they tell it.
 */
final class PendingResponseTest extends TestCase
{
    private const string RESPONSE = "HTTP/1.1 201 Created\r\nX-A: 1\r\nX-A: 2\r\n\r\nbody";

    public function testWaitsForTheResponse(): void
    {
        $connection = self::createConnection();
        $server = $this->createServer(static function (int $count) use ($connection): void {
            if ($count === 3) {
                $connection->receive(self::RESPONSE);
                $connection->close('error', [
                    'a' => 1,
                ]);
            }
        });
        $pending = PendingResponse::fromConnection($connection, $server);

        $this->assertFalse($pending->isTerminated());
        $this->assertSame([], $server->timeouts);

        $response = $pending->getResponse();

        $this->assertSame([INF, INF, INF], $server->timeouts);
        $this->assertTrue($pending->isTerminated());
        $this->assertTrue($pending->wait());
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('Created', $response->getReasonPhrase());
        $this->assertSame(['X-A: 1', 'X-A: 2'], $response->getHeaders());
        $this->assertSame('body', $response->getContent());
        $this->assertSame('error', $response->getErrorOutput());
        $this->assertSame([
            'a' => 1,
        ], $response->getSession());
        $this->assertSame($response, $pending->getResponse());
        $this->assertCount(3, $server->timeouts);
    }

    public function testMovesTheRequestsOnceWithoutWaiting(): void
    {
        $connection = self::createConnection();
        $server = $this->createServer(static function (int $count) use ($connection): void {
            if ($count === 2) {
                $connection->receive(self::RESPONSE);
                $connection->close();
            }
        });
        $pending = PendingResponse::fromConnection($connection, $server);

        $this->assertFalse($pending->wait(0.0));
        $this->assertSame([0.0], $server->timeouts);
        $this->assertTrue($pending->wait(0.0));
        $this->assertTrue($pending->isTerminated());
        $this->assertSame([0.0, 0.0], $server->timeouts);
    }

    public function testWaitsForATimeAtMost(): void
    {
        $server = $this->createServer(static function (): void {
            usleep(10000);
        });
        $pending = PendingResponse::fromConnection(self::createConnection(), $server);
        $start = hrtime(true);

        $this->assertFalse($pending->wait(0.05));

        $this->assertGreaterThanOrEqual(0.05, (hrtime(true) - $start) / 1e9);
        $this->assertGreaterThan(0.0, $server->timeouts[0]);
        $this->assertLessThanOrEqual(0.05, $server->timeouts[0]);
        // What has arrived at the last moment is read
        $this->assertSame(0.0, $server->timeouts[array_key_last($server->timeouts)]);
    }

    public function testTheStartTimeIsTheOneOfPhp(): void
    {
        $connection = self::createConnection();
        $pending = PendingResponse::fromConnection($connection, $this->createServer());

        $this->assertNull($pending->getStartTime());
        $connection->startTimer();
        $this->assertSame($connection->getStartTime(), $pending->getStartTime());
        $connection->close();
        $this->assertSame($connection->getStartTime(), $pending->getStartTime());
        $this->assertNull(PendingResponse::fromResponse(new Response(200, [], ''), new TransferOptions())->getStartTime());
    }

    /**
     * Whatever the exception is: only a TransportException carries it
     */
    public function testARequestThatFailsHasItsErrorOutput(): void
    {
        $connection = self::createConnection();
        $server = $this->createServer(static function () use ($connection): void {
            $connection->close('error', exception: new RuntimeException('failure'));
        });
        $pending = PendingResponse::fromConnection($connection, $server);

        $this->assertSame('', $pending->getErrorOutput());

        self::getException($pending);

        $this->assertSame('error', $pending->getErrorOutput());
    }

    public function testTheErrorOutputIsTheOneOfTheResponse(): void
    {
        $pending = PendingResponse::fromResponse(new Response(200, [], '', errorOutput: 'error'), new TransferOptions());

        $this->assertSame('error', $pending->getErrorOutput());

        $pending = PendingResponse::fromResponse(new Response(200, [], ''), new TransferOptions(onHeaders: static fn () => throw new RuntimeException('failure')));

        $this->assertSame('', $pending->getErrorOutput());
    }

    public function testThrowsTheSameExceptionEachTime(): void
    {
        $exception = new RuntimeException('failure');
        $connection = self::createConnection();
        $server = $this->createServer(static function () use ($connection, $exception): void {
            $connection->close(exception: $exception);
        });
        $pending = PendingResponse::fromConnection($connection, $server);

        $this->assertSame($exception, self::getException($pending));
        $this->assertSame($exception, self::getException($pending));
        $this->assertTrue($pending->isTerminated());
        $pending->cancel();
        $this->assertSame($exception, self::getException($pending));
        $this->assertSame([], $server->stopped);
    }

    public function testCancelStopsTheRequest(): void
    {
        $connection = self::createConnection();
        $server = $this->createServer();
        $pending = PendingResponse::fromConnection($connection, $server);

        $pending->cancel();
        $pending->cancel();

        $this->assertSame([$connection], $server->stopped);
        $this->assertTrue($pending->isTerminated());
        $this->assertSame('canceled', self::getException($pending)?->getMessage());
        $this->assertSame([], $server->timeouts);
    }

    public function testCancelKeepsAResponseThatIsThere(): void
    {
        $connection = self::createConnection();
        $server = $this->createServer();
        $pending = PendingResponse::fromConnection($connection, $server);
        $connection->receive(self::RESPONSE);
        $connection->close();

        $pending->cancel();
        $response = $pending->getResponse();
        $pending->cancel();

        $this->assertSame('body', $response->getContent());
        $this->assertSame($response, $pending->getResponse());
        $this->assertSame([], $server->stopped);
    }

    public function testAResponseThatNobodyWaitsForIsStopped(): void
    {
        $connection = self::createConnection();
        $server = $this->createServer();
        $pending = PendingResponse::fromConnection($connection, $server);

        unset($pending);

        $this->assertSame([$connection], $server->stopped);
    }

    /**
     * It would never end: the server leaves a request alone while one of its callbacks runs.
     *
     * @param Closure(PendingResponse): mixed $wait
     */
    #[DataProvider('provideWaits')]
    public function testACallbackCanNotWaitForItsOwnResponse(Closure $wait): void
    {
        $pending = null;
        $callback = static function () use (&$pending, $wait): void {
            self::assertInstanceOf(PendingResponse::class, $pending);
            $wait($pending);
        };

        foreach ([new TransferOptions(onHeaders: $callback), new TransferOptions(onBody: $callback)] as $options) {
            $connection = self::createConnection($options);
            $server = $this->createServer();
            $pending = PendingResponse::fromConnection($connection, $server);

            try {
                $connection->receive(self::RESPONSE);
                $this->fail('The callback has waited');
            } catch (LogicException $e) {
                $this->assertSame('A callback can not wait for a request whose callback is running, such as its own.', $e->getMessage());
            }

            $this->assertSame([], $server->timeouts);
        }
    }

    /**
     * @return iterable<string, array{Closure(PendingResponse): mixed}>
     */
    public static function provideWaits(): iterable
    {
        yield 'wait()' => [
            static fn (PendingResponse $pending): bool => $pending->wait(),
        ];
        yield 'wait() without waiting' => [
            static fn (PendingResponse $pending): bool => $pending->wait(0.0),
        ];
        yield 'getResponse()' => [
            static fn (PendingResponse $pending): Response => $pending->getResponse(),
        ];
    }

    public function testACallbackCanCancelItsRequest(): void
    {
        $pending = null;
        $parts = [];
        $connection = self::createConnection(new TransferOptions(onBody: static function (string $part) use (&$pending, &$parts): void {
            self::assertInstanceOf(PendingResponse::class, $pending);
            $parts[] = $part;
            $pending->cancel();
            self::assertTrue($pending->wait());
        }));
        $pending = PendingResponse::fromConnection($connection, $this->createServer(static function () use ($connection): void {
            $connection->receive(self::RESPONSE);
        }));

        $this->assertSame('canceled', self::getException($pending)?->getMessage());
        $this->assertSame(['body'], $parts);
    }

    public function testAResponseThatNeededNoPhp(): void
    {
        $response = new Response(200, ['X-A: 1'], 'body');
        $pending = PendingResponse::fromResponse($response, new TransferOptions());

        $this->assertTrue($pending->isTerminated());
        $this->assertTrue($pending->wait());
        $pending->cancel();
        $this->assertSame($response, $pending->getResponse());
    }

    public function testAResponseThatNeededNoPhpIsGivenToTheCallbacks(): void
    {
        $calls = [];

        $response = PendingResponse::fromResponse(
            new Response(404, ['X-A: 1'], 'body', [
                'a' => 1,
            ], 'error', 'Not Found'),
            new TransferOptions(
                onHeaders: static function (int $statusCode, array $headers, string $reasonPhrase) use (&$calls): void {
                    $calls[] = [$statusCode, $headers, $reasonPhrase];
                },
                onBody: static function (string $part) use (&$calls): void {
                    $calls[] = $part;
                },
            )
        )->getResponse();

        $this->assertSame([[404, ['X-A: 1'], 'Not Found'], 'body'], $calls);
        $this->assertEquals(new Response(404, ['X-A: 1'], '', [
            'a' => 1,
        ], 'error', 'Not Found'), $response);
    }

    public function testAnEmptyBodyIsNotGivenToTheCallback(): void
    {
        $response = new Response(200, [], '');

        $pending = PendingResponse::fromResponse($response, new TransferOptions(onBody: static function (): never {
            throw new RuntimeException('There is no body');
        }));

        $this->assertSame($response, $pending->getResponse());
    }

    public function testAResponseThatNeededNoPhpThrowsWhatACallbackHasThrown(): void
    {
        $exception = new RuntimeException('callback');
        $callback = static function () use ($exception): never {
            throw $exception;
        };

        foreach ([new TransferOptions(onHeaders: $callback), new TransferOptions(onBody: $callback)] as $options) {
            $pending = PendingResponse::fromResponse(new Response(200, [], 'body'), $options);

            $this->assertTrue($pending->isTerminated());
            $this->assertSame($exception, self::getException($pending));
            $this->assertSame($exception, self::getException($pending));
        }
    }

    private static function createConnection(TransferOptions $options = new TransferOptions()): Connection
    {
        return new HttpConnection(new Request('GET', '/'), 'secret', $options);
    }

    private static function getException(PendingResponse $pending): ?Throwable
    {
        try {
            $pending->getResponse();
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    /**
     * @param (Closure(int): void)|null $onSelect Gets how many times select() was called
     * @return ServerInterface&object{timeouts: list<float>, stopped: list<Connection>}
     */
    private function createServer(?Closure $onSelect = null): ServerInterface
    {
        return new class($onSelect) implements ServerInterface {
            /**
             * @var list<float>
             */
            public array $timeouts = [];

            /**
             * @var list<Connection>
             */
            public array $stopped = [];

            public function __construct(
                private readonly ?Closure $onSelect,
            ) {
            }

            public function isAvailable(): bool
            {
                throw new LogicException('Not used');
            }

            public function checkAvailability(): void
            {
                throw new LogicException('Not used');
            }

            public function supportsSession(): bool
            {
                throw new LogicException('Not used');
            }

            public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
            {
                throw new LogicException('Not used');
            }

            public function select(float $timeout): void
            {
                $this->timeouts[] = $timeout;

                if ($this->onSelect === null || count($this->timeouts) > 1000) {
                    throw new LogicException('Nothing was expected');
                }

                ($this->onSelect)(count($this->timeouts));
            }

            public function stop(Connection $connection): void
            {
                $this->stopped[] = $connection;
                $connection->close(exception: new TransportException('canceled'));
            }
        };
    }
}
