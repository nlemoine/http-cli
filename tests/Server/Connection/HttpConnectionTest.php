<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server\Connection;

use InvalidArgumentException;
use LogicException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\Connection\HttpConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The server is a socket of the test: what the request looks like when it leaves, and what becomes of the response.
 */
final class HttpConnectionTest extends TestCase
{
    /**
     * @param list<string> $headers
     */
    #[DataProvider('provideRequests')]
    public function testSendsTheRequest(Request $request, string $requestLine, array $headers, string $body = ''): void
    {
        $this->assertSame(
            implode("\r\n", [$requestLine, ...$headers, '', $body]),
            $this->send(new HttpConnection($request, 'secret', new TransferOptions()))
        );
    }

    /**
     * A callback can give up the request, then throw.
     */
    public function testTellsOnceThatPhpHasEnded(): void
    {
        $exception = new TransportException('thrown');
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(onHeaders: static fn () => throw $exception));

        try {
            $connection->interrupt(137);
            $this->fail('The callback was not called');
        } catch (TransportException $e) {
            $this->assertSame($exception, $e);
        }

        $connection->close('last words');
        $connection->close($connection->getErrorOutput(), exception: $exception);

        $errorOutput = "last words\nPHP ended before it sent a response, with the exit code 137.\n";
        $this->assertSame([$errorOutput, $errorOutput], [$connection->getErrorOutput(), $exception->getErrorOutput()]);
    }

    /**
     * Without a notice of PHP next to it.
     */
    public function testABodyThatCanNotBeReadOnlyGivesAnException(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'http-cli-test-');
        $body = fopen($file, 'w');
        $this->assertIsResource($body);
        $messages = [];
        // PHPUnit lowers it, because its own handler gets the notices
        $errorReporting = error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            if ((error_reporting() & $level) !== 0) {
                $messages[] = $message;
            }

            return true;
        });

        try {
            new HttpConnection(new Request('POST', '/', [], $body), 'secret', new TransferOptions());
            $this->fail('The body was accepted');
        } catch (TransportException $e) {
            $this->assertSame('Could not read the body of the request.', $e->getMessage());
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
            fclose($body);
            unlink($file);
        }

        $this->assertSame([], $messages);
    }

    /**
     * @return iterable<string, array{0: Request, 1: string, 2: list<string>, 3?: string}>
     */
    public static function provideRequests(): iterable
    {
        yield 'nothing is added but the host' => [new Request('GET', '/'), 'GET /secret/ HTTP/1.1', ['Host: localhost']];
        yield 'headers in their order' => [
            new Request('GET', 'http://example.com:8080/a?b#c', [['X-B', '1'], ['x-a', ''], ['X-B', '2']]),
            'GET /secret/a?b HTTP/1.1',
            ['Host: example.com:8080', 'X-B: 1', 'x-a: ', 'X-B: 2'],
        ];
        yield 'host of the caller' => [
            new Request('GET', 'http://example.com/', [['X-A', '1'], ['HOST', 'other.example']]),
            'GET /secret/ HTTP/1.1',
            ['X-A: 1', 'HOST: other.example'],
        ];
        yield 'target encoded once' => [new Request('GET', '/a b%20c?é'), 'GET /secret/a%20b%20c?%C3%A9 HTTP/1.1', ['Host: localhost']];
        yield 'string body' => [new Request('POST', '/', [['X-A', '1']], 'a=1'), 'POST /secret/ HTTP/1.1', ['Host: localhost', 'X-A: 1', 'Content-Length: 3'], 'a=1'];
        yield 'body of a GET' => [new Request('GET', '/', [], '0'), 'GET /secret/ HTTP/1.1', ['Host: localhost', 'Content-Length: 1'], '0'];

        foreach (['POST', 'PUT', 'PATCH'] as $method) {
            yield $method . ' without a body' => [new Request($method, '/'), $method . ' /secret/ HTTP/1.1', ['Host: localhost', 'Content-Length: 0']];
        }

        foreach (['DELETE', 'OPTIONS', 'HEAD'] as $method) {
            yield $method . ' without a body' => [new Request($method, '/'), $method . ' /secret/ HTTP/1.1', ['Host: localhost']];
        }

        yield 'the headers that describe the transfer are computed' => [
            new Request('POST', '/', [['content-length', '100'], ['Transfer-Encoding', 'chunked'], ['EXPECT', '100-continue'], ['X-A', '1']], 'abc'),
            'POST /secret/ HTTP/1.1',
            ['Host: localhost', 'X-A: 1', 'Content-Length: 3'],
            'abc',
        ];
        yield 'length of a body that is not there' => [
            new Request('GET', '/', [['Content-Length', '100']]),
            'GET /secret/ HTTP/1.1',
            ['Host: localhost'],
        ];

        // Its real name goes to the script another way. It has no length: it is not a PUT for the caller.
        foreach (['PURGE', 'LINK', 'QUERY', 'get', 'Post', 'put'] as $method) {
            yield $method . ', which the server does not know' => [new Request($method, '/'), 'PUT /secret/ HTTP/1.1', ['Host: localhost']];
        }

        yield 'body of a method the server does not know' => [
            new Request('PURGE', '/', [], 'abc'),
            'PUT /secret/ HTTP/1.1',
            ['Host: localhost', 'Content-Length: 3'],
            'abc',
        ];
    }

    #[DataProvider('provideHosts')]
    public function testDefaultHost(string $url, string $host): void
    {
        $this->assertStringContainsString("\r\nHost: {$host}\r\n", $this->send(new HttpConnection(new Request('GET', $url), 'secret', new TransferOptions())));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideHosts(): iterable
    {
        yield 'path only' => ['/a', 'localhost'];
        yield 'no port' => ['http://example.com/a', 'example.com'];
        yield 'port' => ['https://u:p@Example.com:8443/', 'example.com:8443'];
        yield 'default port of http' => ['http://example.com:80/', 'example.com'];
        yield 'default port of https' => ['https://example.com:443/', 'example.com'];
        yield 'port of https with http' => ['http://example.com:443/', 'example.com:443'];
        yield 'port of http with https' => ['https://example.com:80/', 'example.com:80'];
        yield 'IPv6 address' => ['http://[::1]:8080/', '[::1]:8080'];
    }

    #[DataProvider('provideKnownMethods')]
    public function testSendsAMethodTheServerKnowsAsItIs(string $method): void
    {
        $this->assertStringStartsWith($method . ' /secret/', $this->send(new HttpConnection(new Request($method, '/'), 'secret', new TransferOptions())));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideKnownMethods(): iterable
    {
        foreach ([
            'GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'COPY', 'MOVE',
            'LOCK', 'UNLOCK', 'REPORT', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'M-SEARCH', 'NOTIFY', 'SUBSCRIBE', 'UNSUBSCRIBE', 'SEARCH', 'MKCALENDAR',
        ] as $method) {
            yield $method => [$method];
        }
    }

    public function testSendsAStreamFromItsPositionAndReadsItOnce(): void
    {
        $body = self::createStream('0123456789');
        fseek($body, 4);

        $sent = $this->send(new HttpConnection(new Request('POST', '/', [], $body), 'secret', new TransferOptions()));

        $this->assertStringEndsWith("\r\nContent-Length: 6\r\n\r\n456789", $sent);
        $this->assertSame(10, ftell($body));
        $this->assertStringEndsWith("\r\nContent-Length: 0\r\n\r\n", $this->send(new HttpConnection(new Request('POST', '/', [], $body), 'secret', new TransferOptions())));
    }

    /**
     * The size that the system gives for the file is not the one of what is read.
     */
    public function testSendsAStreamThatHasAFilter(): void
    {
        $body = self::createStream('abcd');
        stream_filter_append($body, 'convert.base64-encode', STREAM_FILTER_READ);

        $this->assertStringEndsWith("\r\nContent-Length: 8\r\n\r\nYWJjZA==", $this->send(new HttpConnection(new Request('POST', '/', [], $body), 'secret', new TransferOptions())));
    }

    public function testSendsALargeBodyWithoutLosingAByte(): void
    {
        $data = '';
        for ($i = 0; $i < 300_000; $i++) {
            $data .= sprintf('%07d.', $i);
        }

        foreach ([$data, self::createStream($data)] as $body) {
            $sent = $this->send(new HttpConnection(new Request('PUT', '/', [], $body), 'secret', new TransferOptions()));

            $this->assertSame(md5($data), md5(explode("\r\n\r\n", $sent, 2)[1]));
        }
    }

    public function testStopsSendingToAServerThatDoesNotReadEverything(): void
    {
        [$connection, $peer] = $this->open(new HttpConnection(new Request('PUT', '/', [], str_repeat('a', 20 * 1024 * 1024)), 'secret', new TransferOptions()));

        $this->assertTrue($connection->isSending());
        $connection->write();
        fread($peer, 100);
        fclose($peer);

        // The first write can still reach the buffer of a socket that is closed
        for ($i = 0; $i < 1000 && $connection->isSending(); $i++) {
            $connection->write();
        }

        $this->assertFalse($connection->isSending());
    }

    public function testRefusesAHeadThatTheServerWouldNotRead(): void
    {
        $head = "GET /secret/ HTTP/1.1\r\nHost: localhost\r\nX-A: \r\n\r\n";
        $longest = str_repeat('a', 80 * 1024 - strlen($head));

        $this->assertSame(80 * 1024, strlen($this->send(new HttpConnection(new Request('GET', '/', [['X-A', $longest]]), 'secret', new TransferOptions()))));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The request line and the headers must not be longer than 81920 bytes, 81921 given.');

        new HttpConnection(new Request('GET', '/', [['X-A', $longest . 'a']]), 'secret', new TransferOptions());
    }

    public function testReadsTheResponse(): void
    {
        [$connection, $peer] = $this->open(new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions()));

        fwrite($peer, "HTTP/1.1 201 Created\r\nConnection: close\r\nX-A: 1\r\n\r\nabc");
        fclose($peer);
        $this->receiveAll($connection);
        $connection->close('error output', [
            'a' => 1,
        ]);

        $this->assertTrue($connection->isClosed());
        $this->assertSame(201, $connection->getStatusCode());
        $this->assertSame('Created', $connection->getReasonPhrase());
        $this->assertSame(['X-A: 1'], $connection->getHeaders());
        $this->assertSame('abc', $connection->getContent());
        $this->assertSame('error output', $connection->getErrorOutput());
        $this->assertSame([
            'a' => 1,
        ], $connection->getSession());
    }

    public function testKeepsEveryPartOfTheBody(): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions());

        $connection->receive("HTTP/1.1 200 OK\r\n\r\nabc");
        $connection->receive('def');
        $connection->close();

        $this->assertSame('abcdef', $connection->getContent());
    }

    public function testDoesNotWaitForASilentServer(): void
    {
        [$connection, $peer] = $this->open(new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions()));
        $start = hrtime(true);

        $this->assertFalse(stream_get_meta_data($connection->getSocket())['blocked']);
        $connection->read();

        $this->assertFalse($connection->isEnded());
        $this->assertFalse($connection->isStarted());
        $this->assertLessThan(1e9, hrtime(true) - $start);
        // Without this variable, the other end would be closed
        fclose($peer);
    }

    public function testGivesTheResponseToTheCallbacksWhileItArrives(): void
    {
        $calls = [];
        $options = new TransferOptions(
            onHeaders: static function (int $statusCode, array $headers, string $reasonPhrase) use (&$calls): void {
                $calls[] = [$statusCode, $headers, $reasonPhrase];
            },
            onBody: static function (string $data) use (&$calls): void {
                $calls[] = $data;
            },
        );
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', $options);

        $connection->receive("HTTP/1.1 200 All good\r\n");
        $this->assertSame([], $calls);
        $connection->receive("X-A: 1\r\n\r\n");
        $this->assertSame([[200, ['X-A: 1'], 'All good']], $calls);
        $connection->receive('abc');
        $connection->receive('');
        $connection->receive('def');
        $connection->close();

        $this->assertSame([[200, ['X-A: 1'], 'All good'], 'abc', 'def'], $calls);
        $this->assertSame('', $connection->getContent());
    }

    public function testTheHeadersComeBeforeTheBodyOfTheSameRead(): void
    {
        $calls = [];
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(
            onHeaders: static function () use (&$calls): void {
                $calls[] = 'headers';
            },
            onBody: static function (string $data) use (&$calls): void {
                $calls[] = $data;
            },
        ));

        $connection->receive("HTTP/1.1 200 OK\r\n\r\nabc");

        $this->assertSame(['headers', 'abc'], $calls);
    }

    public function testKnowsWhetherACallbackRuns(): void
    {
        $states = [];
        $connection = null;
        $callback = static function () use (&$connection, &$states): void {
            self::assertInstanceOf(Connection::class, $connection);
            $states[] = $connection->isInCallback();

            if (count($states) === 2) {
                throw new RuntimeException('callback');
            }
        };
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(onHeaders: $callback, onBody: $callback));

        $this->assertFalse($connection->isInCallback());

        try {
            $connection->receive("HTTP/1.1 200 OK\r\n\r\nabc");
            $this->fail('The callback throws');
        } catch (RuntimeException) {
        }

        $this->assertSame([true, true], $states);
        $this->assertFalse($connection->isInCallback());
    }

    public function testGivesNothingMoreOnceItIsClosed(): void
    {
        $calls = [];
        $connection = null;
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(
            onHeaders: static function () use (&$connection, &$calls): void {
                self::assertInstanceOf(Connection::class, $connection);
                $connection->close();
                $calls[] = 'headers';
            },
            onBody: static function (string $data) use (&$calls): void {
                $calls[] = $data;
            },
        ));

        $connection->receive("HTTP/1.1 200 OK\r\n\r\nabc");

        $this->assertSame(['headers'], $calls);
    }

    /**
     * Something may have arrived meanwhile.
     */
    #[TestWith(['onHeaders'])]
    #[TestWith(['onBody'])]
    public function testTheTimeOfACallbackIsNotASilence(string $name): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(...[
            'idleTimeout' => 0.1,
            $name => static function (): void {
                usleep(200_000);
            },
        ]));

        $connection->receive("HTTP/1.1 200 OK\r\n\r\nabc");

        $this->assertLessThan(0.1, $connection->getIdleTime());
    }

    public function testTheEndIsAnActivity(): void
    {
        [$connection, $peer] = $this->open(new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions()));
        usleep(300_000);
        fclose($peer);
        $this->waitForData($connection);

        $connection->read();

        $this->assertTrue($connection->isEnded());
        $this->assertLessThan(0.2, $connection->getIdleTime());
        usleep(300_000);
        $connection->read();
        $this->assertGreaterThan(0.2, $connection->getIdleTime());
    }

    /**
     * @param callable(Connection): mixed $getter
     */
    #[DataProvider('provideGetters')]
    public function testGivesNoResponseBeforeTheEnd(callable $getter): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions());
        $connection->receive("HTTP/1.1 200 OK\r\n\r\nabc");

        $this->assertFalse($connection->isClosed());
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The response is not complete yet.');

        $getter($connection);
    }

    /**
     * @param callable(Connection): mixed $getter
     */
    #[DataProvider('provideGetters')]
    public function testAFailedRequestHasNoResponse(callable $getter): void
    {
        $exception = new RuntimeException('failed');
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions());
        $connection->receive("HTTP/1.1 200 OK\r\n\r\nabc");
        $connection->close('error output', exception: $exception);

        $this->assertTrue($connection->isClosed());
        $this->assertSame('error output', $connection->getErrorOutput());
        $this->expectExceptionObject($exception);

        $getter($connection);
    }

    /**
     * @return iterable<string, array{callable(Connection): mixed}>
     */
    public static function provideGetters(): iterable
    {
        yield 'status' => [
            static fn (Connection $connection): int => $connection->getStatusCode(),
        ];
        yield 'reason phrase' => [
            static fn (Connection $connection): string => $connection->getReasonPhrase(),
        ];
        yield 'headers' => [
            static fn (Connection $connection): array => $connection->getHeaders(),
        ];
        yield 'content' => [
            static fn (Connection $connection): string => $connection->getContent(),
        ];
        yield 'session' => [
            static fn (Connection $connection): ?array => $connection->getSession(),
        ];
    }

    public function testTheExceptionHasTheErrorOutputOfItsOwnRequest(): void
    {
        $exception = new TransportException('Failed');
        $this->assertSame('', $exception->getErrorOutput());

        // The callback of the second one waits for the first one, and lets its exception go
        foreach (['first', 'second'] as $errorOutput) {
            (new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions()))->close($errorOutput, exception: $exception);
        }

        $this->assertSame('first', $exception->getErrorOutput());
    }

    public function testRefusesAnIncompleteResponse(): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions());
        $connection->receive("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nabc");
        $connection->finish(isBodyOptional: true);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The response ended 1 bytes before the length it announced.');

        $connection->finish();
    }

    public function testReachesTheTimeout(): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(timeout: 0.3));
        $connection->startTimer();
        $connection->checkTimeout();
        $connection->receive('HTTP');
        usleep(400_000);
        $connection->receive('/1.1');

        try {
            $connection->checkTimeout();
            $this->fail('The limit is reached');
        } catch (TimeoutException $e) {
            $this->assertFalse($e->isIdle());
            $this->assertSame('The request took more than 0.3 seconds.', $e->getMessage());
        }
    }

    public function testReachesTheIdleTimeout(): void
    {
        [$connection, $peer] = $this->open(new HttpConnection(new Request('POST', '/', [], 'body'), 'secret', new TransferOptions(idleTimeout: 1.0)));

        // The head. Without it, the time would count the end of open(): PHP needs half a second to close a socket that
        // listens on Windows.
        $connection->write();
        usleep(600_000);
        $connection->checkTimeout();
        $this->assertTrue($connection->isSending());
        $connection->write();
        usleep(600_000);
        $connection->checkTimeout();
        fwrite($peer, 'HTTP');
        $this->waitForData($connection);
        $connection->read();
        usleep(600_000);
        $connection->checkTimeout();
        usleep(600_000);

        try {
            $connection->checkTimeout();
            $this->fail('The limit is reached');
        } catch (TimeoutException $e) {
            $this->assertTrue($e->isIdle());
            $this->assertSame('Nothing was sent or received for 1 seconds.', $e->getMessage());
        }
    }

    public function testTheIdleTimeoutDoesNotCountTheStartOfPhp(): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(idleTimeout: 0.01));
        usleep(20_000);

        $connection->checkTimeout();

        $this->assertFalse($connection->isClosed());
    }

    public function testTheTimeoutDoesNotCountTheTimeBeforePhpIsStarted(): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(timeout: 0.2));
        usleep(300_000);
        $connection->checkTimeout();
        $this->assertNull($connection->getStartTime());

        $connection->startTimer();
        $connection->checkTimeout();

        $this->assertEqualsWithDelta(hrtime(true) / 1e9, $connection->getStartTime(), 0.2);
    }

    public function testNoLimit(): void
    {
        $connection = new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions(timeout: 0.0));
        $connection->startTimer();
        usleep(1000);

        $connection->checkTimeout();

        $this->assertFalse($connection->isClosed());
    }

    public function testFailsWhenNothingListens(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $port = self::getPort($server);
        fclose($server);

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Could not connect to PHP: ');

        (new HttpConnection(new Request('GET', '/'), 'secret', new TransferOptions()))->open($port);
    }

    private function send(Connection $connection): string
    {
        [$connection, $peer] = $this->open($connection);
        stream_set_blocking($peer, false);
        $sent = '';

        while ($connection->isSending()) {
            $connection->write();

            while (($data = (string) fread($peer, 65536)) !== '') {
                $sent .= $data;
            }
        }

        $connection->close();
        stream_set_blocking($peer, true);

        return $sent . stream_get_contents($peer);
    }

    /**
     * @return array{Connection, resource}
     */
    private function open(Connection $connection): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $this->assertNull($connection->getSocket());
        $connection->open(self::getPort($server));
        $this->assertNotNull($connection->getSocket());
        $peer = stream_socket_accept($server, 5);
        $this->assertIsResource($peer);
        $this->assertSame(stream_socket_get_name($peer, true), $connection->getLocalAddress());

        return [$connection, $peer];
    }

    private function receiveAll(Connection $connection): void
    {
        while (! $connection->isEnded()) {
            $this->waitForData($connection);
            $connection->read();
        }
    }

    private function waitForData(Connection $connection): void
    {
        $read = [$connection->getSocket()];
        $write = $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 5));
    }

    /**
     * @param resource $server
     */
    private static function getPort($server): int
    {
        return (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    }

    /**
     * @return resource
     */
    private static function createStream(string $data)
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, $data);
        rewind($stream);

        return $stream;
    }
}
