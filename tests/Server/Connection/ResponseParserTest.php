<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server\Connection;

use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Server\Connection\ResponseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ResponseParserTest extends TestCase
{
    /**
     * @param list<string> $headers
     */
    #[DataProvider('provideHeads')]
    public function testParsesTheHead(string $head, int $statusCode, string $reasonPhrase, array $headers): void
    {
        $parser = new ResponseParser('GET');

        $this->assertSame('body', $parser->parse($head . "\r\n\r\nbody"));
        $parser->finish();

        $this->assertSame($statusCode, $parser->getStatusCode());
        $this->assertSame($reasonPhrase, $parser->getReasonPhrase());
        $this->assertSame($headers, $parser->getHeaders());
    }

    /**
     * @return iterable<string, array{string, int, string, list<string>}>
     */
    public static function provideHeads(): iterable
    {
        $date = 'Date: Thu, 01 Jan 2026 00:00:00 GMT';

        yield 'lines of the server before PHP 8.6' => [
            "HTTP/1.1 200 OK\r\nHost: localhost\r\n{$date}\r\nConnection: close\r\nX-Powered-By: PHP/8.3.0\r\nContent-type: text/html",
            200,
            'OK',
            ['X-Powered-By: PHP/8.3.0', 'Content-type: text/html'],
        ];
        yield 'lines of the server since PHP 8.6' => [
            "HTTP/1.1 201 Created\r\n{$date}\r\nConnection: close\r\nX-A: 1",
            201,
            'Created',
            ['X-A: 1'],
        ];
        yield 'date of the script, the server gives none' => [
            "HTTP/1.1 200 OK\r\nHost: localhost\r\nConnection: close\r\n{$date}\r\nHost: script",
            200,
            'OK',
            [$date, 'Host: script'],
        ];
        yield 'connection and date of the script' => [
            "HTTP/1.1 200 OK\r\nConnection: close\r\nConnection: close\r\n{$date}",
            200,
            'OK',
            ['Connection: close', $date],
        ];
        yield 'nothing of the server' => ["HTTP/1.1 200 OK\r\nX-A: 1\r\n{$date}\r\nConnection: close", 200, 'OK', ['X-A: 1', $date, 'Connection: close']];
        yield 'a name that starts like one of the server' => ["HTTP/1.1 200 OK\r\nConnection: closed\r\nHostname: a", 200, 'OK', ['Connection: closed', 'Hostname: a']];
        yield 'no header' => ['HTTP/1.1 500 Internal Server Error', 500, 'Internal Server Error', []];
        yield 'no reason phrase' => ['HTTP/1.1 999', 999, '', []];
        yield 'empty reason phrase' => ['HTTP/1.0 100 ', 100, '', []];
        yield 'status line of the script' => ['HTTP/2 404 Nope at all', 404, 'Nope at all', []];
        yield 'repeated and empty headers' => ["HTTP/1.1 200 OK\r\nX-A: 1\r\nx-a:2\r\nX-Empty:", 200, 'OK', ['X-A: 1', 'x-a:2', 'X-Empty:']];
    }

    public function testParsesAResponseReceivedByteByByte(): void
    {
        $parser = new ResponseParser('GET');
        $body = '';

        foreach (str_split("HTTP/1.1 200 OK\r\nX-A: 1\r\n\r\n\r\n\r\nbody") as $byte) {
            $body .= $parser->parse($byte);
        }

        $parser->finish();

        $this->assertSame("\r\n\r\nbody", $body);
        $this->assertSame(['X-A: 1'], $parser->getHeaders());
    }

    public function testKnowsNothingBeforeTheEndOfTheHead(): void
    {
        $parser = new ResponseParser('GET');

        $this->assertFalse($parser->isStarted());
        $this->assertSame('', $parser->parse(''));
        $this->assertFalse($parser->isStarted());
        $this->assertSame('', $parser->parse("HTTP/1.1 200 OK\r\nX-A: 1\r\n"));
        $this->assertTrue($parser->isStarted());
        $this->assertNull($parser->getStatusCode());
        $this->assertSame([], $parser->getHeaders());

        $parser->parse("\r\n");

        $this->assertTrue($parser->isStarted());
        $this->assertSame(200, $parser->getStatusCode());
    }

    #[DataProvider('provideInvalidHeads')]
    public function testRefusesAnInvalidHead(string $head, string $message): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($message);

        (new ResponseParser('GET'))->parse($head . "\r\n\r\n");
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidHeads(): iterable
    {
        foreach ([
            'empty' => '',
            'not HTTP' => 'Status: 200 OK',
            'text before' => ' HTTP/1.1 200 OK',
            'no version' => 'HTTP 200 OK',
            'version too long' => 'HTTP/11.1 200 OK',
            'two digits' => 'HTTP/1.1 20 OK',
            'four digits' => 'HTTP/1.1 2000 OK',
            'starts with zero' => 'HTTP/1.1 099 OK',
            'not digits' => 'HTTP/1.1 2x0 OK',
            'text after the digits' => 'HTTP/1.1 200OK',
            'line feed' => "HTTP/1.1 200 OK\nX-A: 1",
            'line feed at the end' => "HTTP/1.1 200\n",
            'NUL byte' => "HTTP/1.1 200 \0",
        ] as $name => $line) {
            yield 'status line: ' . $name => [$line, 'PHP sent an invalid status line.'];
        }

        foreach ([
            'no colon' => 'foo',
            'empty name' => ': foo',
            'space in the name' => 'X Foo: 1',
            'space before the colon' => 'X-Foo : 1',
            'folded' => "X-A: 1\r\n 2",
            'line feed' => "X-A: 1\nX-B: 2",
            'line feed at the end' => "X-A: 1\n",
            'carriage return' => "X-A: 1\rX-B: 2",
            'NUL byte' => "X-A: \0",
        ] as $name => $line) {
            yield 'header line: ' . $name => ["HTTP/1.1 200 OK\r\n" . $line, 'PHP sent an invalid header line.'];
        }
    }

    public function testRefusesAHeadThatNeverEnds(): void
    {
        $parser = new ResponseParser('GET');
        $parser->parse("HTTP/1.1 200 OK\r\nX-A: ");
        $size = 21;

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('PHP sent more than 1048576 bytes of headers.');

        while ($size < 2 * 1024 * 1024) {
            $parser->parse(str_repeat('a', 65536));
            $size += 65536;
            $this->assertLessThanOrEqual(1024 * 1024, $size);
        }
    }

    public function testTheLimitOfTheHeadCountsNothingElse(): void
    {
        $head = 'HTTP/1.1 200 OK' . "\r\nX-A: ";
        $head .= str_repeat('a', 1024 * 1024 - strlen($head));

        $parser = new ResponseParser('GET');
        $body = $parser->parse($head . "\r\n\r\n" . str_repeat('b', 1024));

        $this->assertSame(1024, strlen($body));

        $this->expectException(TransportException::class);

        (new ResponseParser('GET'))->parse($head . "a\r\n\r\n");
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRefusesAResponseThatEndsInItsHead(bool $isBodyOptional): void
    {
        $parser = new ResponseParser('GET');
        $parser->parse("HTTP/1.1 200 OK\r\nX-A: 1");

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The response ended before the end of its headers.');

        $parser->finish($isBodyOptional);
    }

    public function testRefusesABodyShorterThanItsLength(): void
    {
        $parser = new ResponseParser('GET');

        $this->assertSame('abc', $parser->parse("HTTP/1.1 200 OK\r\ncontent-LENGTH:  6 \r\n\r\nabc"));
        $this->assertSame('de', $parser->parse('de'));
        $parser->finish(isBodyOptional: true);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The response ended 1 bytes before the length it announced.');

        $parser->finish();
    }

    public function testStopsAtTheLengthOfTheBody(): void
    {
        $parser = new ResponseParser('GET');

        $this->assertSame('ab', $parser->parse("HTTP/1.1 200 OK\r\nContent-Length: 3\r\nContent-Length: 3\r\n\r\nab"));
        $this->assertSame('c', $parser->parse('cde'));
        $this->assertSame('', $parser->parse('fgh'));
        $parser->finish();
    }

    public function testAnEmptyBodyHasALengthToo(): void
    {
        $parser = new ResponseParser('GET');

        $this->assertSame('', $parser->parse("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\nabc"));
        $parser->finish();
    }

    #[DataProvider('provideInvalidLengths')]
    public function testRefusesAnInvalidLength(string $headers): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('PHP sent an invalid Content-Length header.');

        (new ResponseParser('GET'))->parse("HTTP/1.1 200 OK\r\n{$headers}\r\n\r\n");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidLengths(): iterable
    {
        yield 'empty' => ['Content-Length:'];
        yield 'negative' => ['Content-Length: -1'];
        yield 'not a number' => ['Content-Length: 1a'];
        yield 'list' => ['Content-Length: 1, 1'];
        yield 'two values' => ["Content-Length: 1\r\nContent-Length: 2"];
    }

    #[DataProvider('provideResponsesWithoutABody')]
    public function testIgnoresTheBodyOfAResponseThatHasNone(string $method, int $statusCode): void
    {
        $parser = new ResponseParser($method);

        $this->assertSame('', $parser->parse("HTTP/1.1 {$statusCode} X\r\nContent-Length: 100\r\n\r\nabc"));
        $this->assertSame('', $parser->parse('def'));
        $parser->finish();

        $this->assertSame($statusCode, $parser->getStatusCode());
        $this->assertSame(['Content-Length: 100'], $parser->getHeaders());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideResponsesWithoutABody(): iterable
    {
        yield 'HEAD' => ['HEAD', 200];
        yield '204' => ['GET', 204];
        yield '304' => ['GET', 304];
    }

    /**
     * @param list<string> $headers
     */
    #[DataProvider('provideCgiHeads')]
    public function testParsesTheHeadOfACgiResponse(string $head, int $statusCode, string $reasonPhrase, array $headers): void
    {
        foreach ([
            $head . "\r\nbody" => 1,
            $head . "\r\n\r\n\r\nbody" => 1,
            $head . "\r\nbody " => 65536,
        ] as $response => $size) {
            $parser = new ResponseParser('GET', isStatusLineOptional: true);
            $body = implode('', array_map($parser->parse(...), str_split($response, $size)));
            $parser->finish();

            $this->assertSame(substr($response, strlen($head) + 2), $body);
            $this->assertSame($statusCode, $parser->getStatusCode());
            $this->assertSame($reasonPhrase, $parser->getReasonPhrase());
            $this->assertSame($headers, $parser->getHeaders());
        }
    }

    /**
     * @return iterable<string, array{string, int, string, list<string>}>
     */
    public static function provideCgiHeads(): iterable
    {
        yield 'no status' => ["X-A: 1\r\nX-B: 2\r\n", 200, 'OK', ['X-A: 1', 'X-B: 2']];
        yield 'no header' => ['', 200, 'OK', []];
        yield 'status first' => ["Status: 404 Not Found\r\nX-A: 1\r\n", 404, 'Not Found', ['X-A: 1']];
        yield 'status after' => ["X-A: 1\r\nstatus:404\r\nX-B: 2\r\n", 404, '', ['X-A: 1', 'X-B: 2']];
        yield 'status only' => ["Status: 999 All good\r\n", 999, 'All good', []];
        yield 'status line' => ["HTTP/1.1 201 Created\r\nX-A: 1\r\n", 201, 'Created', ['X-A: 1']];
        // The built-in server writes them itself, not php-cgi
        yield 'headers of the built-in server' => ["Host: a\r\nConnection: close\r\n", 200, 'OK', ['Host: a', 'Connection: close']];
    }

    #[TestWith(["Status: 404 Not Found\r\nStatus: 200 OK\r\n"])]
    #[TestWith(["HTTP/1.1 200 OK\r\nStatus: 200 OK\r\n"])]
    #[TestWith(["Status: 99\r\n"])]
    #[TestWith(["Status: 1000\r\n"])]
    #[TestWith(["Status: 2000 OK\r\n"])]
    #[TestWith(["Status: OK\r\n"])]
    #[TestWith(["Status:\r\n"])]
    #[TestWith(["HTTP/1.1 OK\r\n"])]
    public function testRefusesAnInvalidCgiStatus(string $head): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('PHP sent an invalid status');

        (new ResponseParser('GET', isStatusLineOptional: true))->parse($head . "\r\n");
    }

    public function testRefusesAnInvalidCgiHeader(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('PHP sent an invalid header line.');

        (new ResponseParser('GET', isStatusLineOptional: true))->parse("foo\r\n\r\n");
    }
}
