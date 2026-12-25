<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server\Connection;

use InvalidArgumentException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\FastCgiConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The server is a socket of the test: the records of the request, and what becomes of the ones of the response.
 */
final class FastCgiConnectionTest extends TestCase
{
    private const string END = "\1\3\0\1\0\x08\0\0\0\0\0\0\0\0\0\0";

    public function testSendsTheRecordsOfTheRequest(): void
    {
        $connection = new FastCgiConnection(new Request('POST', '/', [], 'body'), [
            'A' => 'b',
            'C' => str_repeat('d', 128),
            '12' => '',
        ], new TransferOptions());

        $this->assertSame([
            // The role of a responder, and a connection that ends with the request
            [1, "\0\1\0\0\0\0\0\0"],
            [4, "\1\1Ab\1\x80\0\0\x80C" . str_repeat('d', 128) . "\2\0" . '12' . "\x0E\1CONTENT_LENGTH4"],
            [4, ''],
            [5, 'body'],
            [5, ''],
        ], self::readRecords($this->send($connection)));
    }

    #[TestWith(['GET', '', null])]
    #[TestWith(['POST', '', '0'])]
    #[TestWith(['PUT', '', '0'])]
    #[TestWith(['PATCH', '', '0'])]
    #[TestWith(['GET', 'abc', '3'])]
    #[TestWith(['PURGE', 'abc', '3'])]
    public function testTheLengthIsTheOneOfTheBody(string $method, string $body, ?string $length): void
    {
        // The one of the caller would make PHP wait, or lose the end of the body
        $records = self::readRecords($this->send(new FastCgiConnection(new Request($method, '/', [], $body), [
            'CONTENT_LENGTH' => '100',
        ], new TransferOptions())));

        $this->assertSame($length === null ? [] : [
            'CONTENT_LENGTH' => $length,
        ], self::readParams($records));
    }

    /**
     * PHP reads each record alone.
     */
    public function testAPairIsNeverSplit(): void
    {
        $params = [];
        for ($i = 0; $i < 400; $i++) {
            $params['NAME_' . $i] = str_repeat(chr(65 + $i % 26), $i * 7);
        }
        // The longest one: five bytes give the lengths
        $params['LONGEST'] = str_repeat('a', 65535 - 5 - 7);

        $records = self::readRecords($this->send(new FastCgiConnection(new Request('GET', '/'), $params, new TransferOptions())));

        $this->assertGreaterThan(5, count($records));
        $this->assertSame($params, self::readParams($records));
    }

    /**
     * An empty record would say that there is no other parameter.
     */
    public function testAPairThatFillsTheFirstRecord(): void
    {
        $params = [
            'LONGEST' => str_repeat('a', 65535 - 5 - 7),
            'A' => 'b',
        ];

        $records = self::readRecords($this->send(new FastCgiConnection(new Request('GET', '/'), $params, new TransferOptions())));

        $this->assertSame([65535, 4, 0], array_map(strlen(...), array_column(array_filter($records, static fn (array $record): bool => $record[0] === 4), 1)));
        $this->assertSame($params, self::readParams($records));
    }

    public function testRefusesAPairThatDoesNotFitInARecord(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"HTTP_X_A" is too long for FastCGI: 65535 bytes with its name at most.');

        new FastCgiConnection(new Request('GET', '/'), [
            'HTTP_X_A' => str_repeat('a', 65535 - 5 - 7),
        ], new TransferOptions());
    }

    public function testSendsALargeBodyWithoutLosingAByte(): void
    {
        $data = '';
        for ($i = 0; $i < 100_000; $i++) {
            $data .= sprintf('%07d.', $i);
        }
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        fwrite($stream, $data);
        rewind($stream);

        foreach ([$data, $stream] as $body) {
            $records = self::readRecords($this->send(new FastCgiConnection(new Request('PUT', '/', [], $body), [], new TransferOptions())));

            $this->assertSame('800000', self::readParams($records)['CONTENT_LENGTH']);
            $contents = array_column(array_filter($records, static fn (array $record): bool => $record[0] === 5), 1);
            // An empty record ends the body, any other one would hide the rest
            $this->assertSame([count($contents) - 1], array_keys($contents, '', true));
            $this->assertSame(md5($data), md5(implode('', $contents)));
        }
    }

    public function testReadsTheResponse(): void
    {
        $connection = $this->receive(
            self::record(7, 'first '),
            self::record(6, "Status: 201 Created\r\nX-A"),
            self::record(6, ''),
            self::record(6, ": 1\r\n\r\na", 5),
            self::record(7, 'second'),
            self::record(6, str_repeat('b', 65535), 255),
            self::END,
        );

        $this->assertTrue($connection->isResponseSent());
        $connection->finish();
        $this->assertSame('first second', $connection->getStderr());
        $connection->close();
        $this->assertSame(201, $connection->getStatusCode());
        $this->assertSame('Created', $connection->getReasonPhrase());
        $this->assertSame(['X-A: 1'], $connection->getHeaders());
        $this->assertSame('a' . str_repeat('b', 65535), $connection->getContent());
    }

    public function testReadsARecordReceivedByteByByte(): void
    {
        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions()));

        foreach (str_split(self::record(6, "\r\nabc", 3) . self::END) as $byte) {
            $this->assertFalse($connection->isResponseSent());
            fwrite($peer, $byte);
            $this->waitForData($connection);
            $connection->read();
        }

        $this->assertTrue($connection->isResponseSent());
        $connection->close();
        $this->assertSame('abc', $connection->getContent());
    }

    /**
     * PHP reads until the end of the connection once the script has ended. On macOS, it could wait forever if the end came
     * at this moment.
     */
    #[TestWith([''])]
    #[TestWith(['body'])]
    public function testEndsItsSideOfTheConnectionBeforeTheResponse(string $body): void
    {
        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('POST', '/', [], $body), [], new TransferOptions()));

        while ($connection->isSending()) {
            $connection->write();
        }

        $this->assertConnectionEnds($peer);
        fwrite($peer, self::record(6, "\r\nok") . self::END);
        $this->waitForData($connection);
        $connection->read();
        $this->assertTrue($connection->isResponseSent());
    }

    /**
     * PHP doesn't wait for the end of a body of a known length: the last record comes with the last bytes.
     */
    public function testTheEndOfTheBodyComesWithIt(): void
    {
        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions()));
        $connection->write();
        $this->assertFalse($connection->isSending());
        $this->assertStringEndsWith("\1\5\0\1\0\0\0\0", (string) fread($peer, 8192));

        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('PUT', '/', [], 'body'), [], new TransferOptions()));
        $connection->write();
        $connection->write();
        $this->assertFalse($connection->isSending());
        $this->assertStringEndsWith("body\1\5\0\1\0\0\0\0", (string) stream_get_contents($peer));
    }

    /**
     * The script can do it: a form is refused before its end for example.
     */
    public function testAResponseCanComeBeforeTheEndOfTheBody(): void
    {
        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('PUT', '/', [], str_repeat('a', 20 * 1024 * 1024)), [], new TransferOptions()));
        $connection->write();
        fwrite($peer, self::record(6, "\r\nok") . self::END);
        $this->waitForData($connection);

        $this->assertTrue($connection->isSending());
        $connection->read();

        $this->assertFalse($connection->isSending());
        $connection->write();
        $this->assertFalse($connection->isSending());
        // PHP waits for the end of the connection before it ends or takes another request
        $this->assertConnectionEnds($peer);
        $connection->close();
        $this->assertSame('ok', $connection->getContent());
    }

    #[DataProvider('provideInvalidRecords')]
    public function testRefusesAnInvalidRecord(string $data, string $message): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($message);

        $this->receive(self::record(6, "\r\nok"), $data);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidRecords(): iterable
    {
        $invalid = 'PHP sent an invalid FastCGI record.';

        yield 'not FastCGI' => ["HTTP/1.1 200 OK\r\n\r\n", $invalid];
        yield 'unknown version' => ["\2" . substr(self::END, 1), $invalid];
        yield 'another request' => ["\1\6\0\2\0\0\0\0", $invalid];
        yield 'another request, high byte' => ["\1\6\1\1\0\0\0\0", $invalid];
        yield 'management record' => ["\1\6\0\0\0\0\0\0", $invalid];
        // From the client to PHP only
        foreach ([0, 1, 2, 4, 5, 8, 9, 10, 11, 255] as $type) {
            yield 'type ' . $type => [self::record($type, ''), $invalid];
        }
        yield 'end that is too short' => [self::record(3, "\0\0\0\0\0"), $invalid];
        yield 'end that is too long' => [self::record(3, str_repeat("\0", 9)), $invalid];
        yield 'refused request' => [self::record(3, "\0\0\0\0\1\0\0\0"), 'PHP refused the request, with the FastCGI status 1.'];
        yield 'output after the end' => [self::END . self::record(6, 'more'), 'PHP sent something after the end of the response.'];
        yield 'another end' => [self::END . self::END, 'PHP sent something after the end of the response.'];
        yield 'one byte after the end' => [self::END . "\1", 'PHP sent something after the end of the response.'];
    }

    public function testRefusesWhatComesAfterTheEndInAnotherRead(): void
    {
        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions()));
        fwrite($peer, self::record(6, "\r\nok") . self::END);
        $this->waitForData($connection);
        $connection->read();
        $this->assertTrue($connection->isResponseSent());
        fwrite($peer, "\1");
        $this->waitForData($connection);

        $this->expectException(TransportException::class);
        $connection->read();
    }

    /**
     * It is never a response, nor the death of PHP before any response, which gives a 500.
     */
    #[TestWith(["\1"])]
    #[TestWith(["\1\6\0\1\0\7\0\0\r\nab"])]
    #[TestWith(["\1\6\0\1\0\4\7\0\r\nab"])]
    #[TestWith(["\1\3\0\1\0\x08\0\0\0\0\0\0"])]
    public function testATruncatedRecordIsNotTheEnd(string $data): void
    {
        $connection = $this->receive($data);

        $this->assertTrue($connection->isEnded());
        $this->assertTrue($connection->isStarted());
        $this->assertFalse($connection->isResponseSent());
        $this->expectException(TransportException::class);
        $connection->finish();
    }

    /**
     * The error output comes first, the script may have died just after.
     */
    public function testTheErrorOutputIsNotTheStartOfAResponse(): void
    {
        $connection = $this->receive(self::record(7, 'reason'));

        $this->assertFalse($connection->isStarted());
        $this->assertSame('reason', $connection->getStderr());
    }

    public function testKeepsTheEndOfTheErrorOutput(): void
    {
        $records = array_map(static fn (int $i): string => self::record(7, str_repeat(chr(65 + $i), 60_000)), range(0, 19));

        $stderr = $this->receive(...$records)->getStderr();

        $this->assertSame(1024 * 1024, strlen($stderr));
        $this->assertStringEndsWith(str_repeat('T', 60_000), $stderr);
    }

    /**
     * Each one announces 65,790 bytes and gives none.
     */
    public function testTheSizeOfARecordAllocatesNothing(): void
    {
        $header = "\1\6\0\1\xFF\xFF\xFF\0";
        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions()));
        fwrite($peer, $header);
        $this->waitForData($connection);
        memory_reset_peak_usage();
        $memory = memory_get_usage();

        $connection->read();

        // Only the buffer of the read, and its copy
        $this->assertLessThan(200_000, memory_get_peak_usage() - $memory);
        $this->assertFalse($connection->isResponseSent());
    }

    public function testACallbackCanGiveUpTheRequest(): void
    {
        $connection = null;
        $received = '';
        $connection = new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions(onBody: static function (string $data) use (&$connection, &$received): void {
            $received .= $data;
            $connection?->close();
        }));
        [, $peer] = $this->open($connection);
        fwrite($peer, self::record(6, "\r\na") . self::record(6, 'b') . self::END);
        $this->waitForData($connection);

        $connection->read();

        $this->assertSame('a', $received);
    }

    /**
     * A process started while the connection is open has a copy of the socket: closing the one of this process would not
     * end the connection.
     */
    public function testAnInheritedSocketDoesNotKeepTheConnectionOpen(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('There is no php-cgi there');
        }

        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions()));
        while ($connection->isSending()) {
            $connection->write();
        }
        $process = new Process(['sleep', '30']);
        $process->start();

        try {
            fwrite($peer, self::record(6, "\r\n") . self::END);
            $this->waitForData($connection);
            $connection->read();

            $this->assertConnectionEnds($peer);
            $this->assertTrue($process->isRunning());
        } finally {
            $process->stop(0);
        }
    }

    /**
     * The system accepts a connection for a process that is about to end too: the answer says that PHP is there.
     */
    public function testAsksAKeptServerWhetherItIsThere(): void
    {
        // The connection waits for it: another process gives each answer, then ends the request
        $server = new Process([PHP_BINARY, '-r', <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            foreach (array_slice($argv, 1) as $answer) {
                $connection = stream_socket_accept($server, 10);
                echo bin2hex(fread($connection, 16)), ' ';
                fwrite($connection, hex2bin($answer));
                if (strlen($answer) === 16) {
                    echo bin2hex(fread($connection, 16));
                    fwrite($connection, "\1\6\0\1\0\4\0\0\r\nok\1\3\0\1\0\x08\0\0\0\0\0\0\0\0\0\0");
                    stream_get_contents($connection);
                }
                echo "\n";
                fclose($connection);
            }
            PHP
            , '010a000000000000', '', '010a0000', '010b000000000000']);
        $server->start();
        $server->waitUntil(static fn (string $type, string $data): bool => str_contains($server->getOutput(), "\n"));
        $address = 'tcp://' . trim($server->getOutput());
        $create = static fn (): FastCgiConnection => new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions(), true);

        $connection = $create();
        $connection->open($address);
        $this->assertNotNull($connection->getSocket());
        while (! $connection->isResponseSent()) {
            $connection->write();
            $this->waitForData($connection);
            $connection->read();
        }
        while (! $connection->isEnded()) {
            // PHP can still use what the request has
            $this->assertFalse($connection->isServerReady());
            $this->waitForData($connection);
            $connection->read();
        }
        $this->assertTrue($connection->isServerReady());

        for ($i = 0; $i < 2; $i++) {
            $connection = $create();
            $connection->open($address);
            $this->assertNull($connection->getSocket());
            $this->assertFalse($connection->isServerReady());
        }

        $connection->open($address);
        $this->assertNull($connection->getSocket());
        $server->wait();
        // The question is not about a request, and has the end of a line in its padding, for a program that waits for one.
        // The connection can stay open after the request that follows.
        $question = '01090000000008000d0a0d0a0d0a0d0a ';
        $this->assertSame([$question . '01010001000800000001010000000000', $question, $question, $question], array_slice(explode("\n", trim($server->getOutput(), "\n")), 1));
    }

    /**
     * Something has suspended the process: another one gets the request.
     */
    public function testLeavesAKeptServerThatSaysNothing(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $connection = new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions(), true);

        $connection->open('tcp://' . stream_socket_get_name($server, false));

        $this->assertNull($connection->getSocket());
    }

    public function testAServerThatIsNotKeptIsNeverReady(): void
    {
        $this->assertNull($this->receive(self::record(6, "\r\n"), self::END)->isServerReady());
    }

    /**
     * The file is there before php-cgi listens.
     */
    public function testTheFirstConnectionCanBeRefused(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('There is no Unix socket there');
        }

        $path = sys_get_temp_dir() . '/n5s-test-' . bin2hex(random_bytes(4));
        $connection = new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions());

        try {
            $connection->open('unix://' . $path);
            $this->assertNull($connection->getSocket());

            // The file stays there without its server
            $server = stream_socket_server('unix://' . $path);
            $this->assertIsResource($server);
            fclose($server);
            $this->assertFileExists($path);
            $connection->open('unix://' . $path);
            $this->assertNull($connection->getSocket());

            unlink($path);
            $server = stream_socket_server('unix://' . $path);
            $connection->open('unix://' . $path);
            $this->assertNotNull($connection->getSocket());
        } finally {
            @unlink($path);
        }
    }

    public function testAnotherErrorIsNotTriedAgain(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('There is no Unix socket there');
        }

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Could not connect to PHP: ');

        // Not a directory
        (new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions()))->open('unix:///dev/null/socket');
    }

    /**
     * It gets the silenced errors too.
     */
    public function testAnErrorHandlerSeesNothingOfTheAttempts(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('There is no Unix socket there');
        }

        $errors = [];
        set_error_handler(static function (int $severity, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });
        $connection = new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions());

        try {
            $connection->open('unix://' . sys_get_temp_dir() . '/missing');
            trigger_error('still there');
        } finally {
            restore_error_handler();
        }

        $this->assertNull($connection->getSocket());
        $this->assertSame(['still there'], $errors);
    }

    /**
     * @param resource $peer
     */
    private function assertConnectionEnds($peer): void
    {
        stream_set_blocking($peer, false);

        for ($end = microtime(true) + 5; ! feof($peer) && microtime(true) < $end;) {
            if (fread($peer, 65536) === '') {
                usleep(1000);
            }
        }

        $this->assertTrue(feof($peer));
    }

    private static function record(int $type, string $content, int $padding = 0): string
    {
        return pack('CCnnCx', 1, $type, 1, strlen($content), $padding) . $content . str_repeat("\0", $padding);
    }

    /**
     * @return list<array{int, string}>
     */
    private static function readRecords(string $data): array
    {
        $records = [];

        for ($offset = 0; $offset < strlen($data); $offset += 8 + $header['length'] + $header['padding']) {
            $header = unpack('Cversion/Ctype/nid/nlength/Cpadding', $data, $offset);
            self::assertIsArray($header);
            self::assertSame([1, 1], [$header['version'], $header['id']]);
            $records[] = [$header['type'], substr($data, $offset + 8, $header['length'])];
        }

        return $records;
    }

    /**
     * Reads each record alone, as PHP does.
     *
     * @param list<array{int, string}> $records
     * @return array<string, string>
     */
    private static function readParams(array $records): array
    {
        $params = [];

        foreach ($records as [$type, $content]) {
            for ($offset = 0; $type === 4 && $offset < strlen($content); $offset += $lengths[0] + $lengths[1]) {
                $lengths = [];
                foreach ([0, 1] as $i) {
                    $isLong = ord($content[$offset]) > 127;
                    $lengths[$i] = $isLong ? unpack('N', $content, $offset)[1] & 0x7FFFFFFF : ord($content[$offset]);
                    $offset += $isLong ? 4 : 1;
                }
                self::assertLessThanOrEqual(strlen($content), $offset + $lengths[0] + $lengths[1]);
                $params[substr($content, $offset, $lengths[0])] = substr($content, $offset + $lengths[0], $lengths[1]);
            }
        }

        return $params;
    }

    private function send(FastCgiConnection $connection): string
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
     * Gives the records to a connection until the server closes it.
     */
    private function receive(string ...$records): FastCgiConnection
    {
        [$connection, $peer] = $this->open(new FastCgiConnection(new Request('GET', '/'), [], new TransferOptions()));

        foreach ($records as $record) {
            for ($offset = 0; $offset < strlen($record); $offset += 8000) {
                fwrite($peer, substr($record, $offset, 8000));
                $this->waitForData($connection);
                $connection->read();
            }
        }

        fclose($peer);

        while (! $connection->isEnded()) {
            $this->waitForData($connection);
            $connection->read();
        }

        return $connection;
    }

    /**
     * @return array{FastCgiConnection, resource}
     */
    private function open(FastCgiConnection $connection): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $connection->open('tcp://' . stream_socket_get_name($server, false));
        $this->assertNotNull($connection->getSocket());
        $peer = stream_socket_accept($server, 5);
        $this->assertIsResource($peer);

        return [$connection, $peer];
    }

    private function waitForData(FastCgiConnection $connection): void
    {
        $read = [$connection->getSocket()];
        $write = $except = null;

        if (stream_select($read, $write, $except, 5) !== 1) {
            throw new RuntimeException('Nothing was received.');
        }
    }
}
