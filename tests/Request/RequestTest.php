<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Request;

use InvalidArgumentException;
use n5s\HttpCli\Request\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class RequestTest extends TestCase
{
    public function testARequestHoldsWhatItWasGiven(): void
    {
        $request = new Request('POST', 'http://example.com/a?b=1', [['X-One', '1'], ['X-Two', '2']], 'body');

        $this->assertSame('POST', $request->method);
        $this->assertSame('http://example.com/a?b=1', $request->url);
        $this->assertSame([['X-One', '1'], ['X-Two', '2']], $request->headers);
        $this->assertSame('body', $request->body);
    }

    public function testARequestAddsNothing(): void
    {
        $request = new Request('GET', '/');

        $this->assertSame([], $request->headers);
        $this->assertSame('', $request->body);
    }

    #[DataProvider('validMethodsProvider')]
    public function testTheMethodIsKeptAsGiven(string $method): void
    {
        $this->assertSame($method, (new Request($method, '/'))->method);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validMethodsProvider(): iterable
    {
        yield 'usual' => ['GET'];
        yield 'not in the HTTP specification' => ['PURGE'];
        yield 'lowercase' => ['get'];
        yield 'dash' => ['M-SEARCH'];
        yield 'every other character of a token' => ["!#$%&'*+.^_`|~09"];
    }

    #[DataProvider('invalidMethodsProvider')]
    public function testAMethodThatIsNotATokenIsRefused(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('method');

        new Request($method, '/');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidMethodsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['G ET'];
        yield 'space around' => [' GET'];
        yield 'header injection' => ["GET\r\nX: y"];
        yield 'ends with a line feed' => ["GET\n"];
        yield 'NUL' => ["GET\0"];
        yield 'separator' => ['GET/'];
        yield 'not ASCII' => ['GÉT'];
    }

    #[DataProvider('validUrlsProvider')]
    public function testTheUrlIsKeptAsGiven(string $url): void
    {
        $this->assertSame($url, (new Request('GET', $url))->url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validUrlsProvider(): iterable
    {
        yield 'http' => ['http://h/p?q=1'];
        yield 'https with a port' => ['https://h:8443'];
        yield 'path only' => ['/p'];
        yield 'path only with an empty query' => ['/p?'];
        yield 'bytes a server decodes itself' => ["/a b/é?x=\t"];
    }

    #[DataProvider('invalidUrlsProvider')]
    public function testAnInvalidUrlIsRefused(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('URL');

        new Request('GET', $url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUrlsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'other scheme' => ['ftp://h/'];
        yield 'no scheme' => ['h/p'];
        yield 'line feed in the path' => ["/a\nb"];
        yield 'carriage return in the query' => ["http://h/?a\r"];
        yield 'NUL' => ["/a\0"];
    }

    #[DataProvider('targetsProvider')]
    public function testGetRequestTarget(string $url, string $expected): void
    {
        $this->assertSame($expected, (new Request('GET', $url))->getRequestTarget());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function targetsProvider(): iterable
    {
        yield 'no path' => ['http://h', '/'];
        yield 'no path but a query' => ['http://h?a', '/?a'];
        yield 'empty query' => ['http://h/a?', '/a?'];
        yield 'fragment' => ['http://h/a?b#c', '/a?b'];
        yield 'user, password and port' => ['http://u:p@h:81/a', '/a'];
        yield 'slashes and dot segments' => ['//a//../b/.', '//a//../b/.'];
        yield 'printable characters are kept' => [
            '/!"$%&\'()*+,-./:;<=>@[\]^_`{|}~?!"$%&\'()*+,-./:;<=>?@[\]^_`{|}~',
            '/!"$%&\'()*+,-./:;<=>@[\]^_`{|}~?!"$%&\'()*+,-./:;<=>?@[\]^_`{|}~',
        ];
        yield 'what is encoded is not encoded again' => ['/%20%e9?%20', '/%20%e9?%20'];
        yield 'other bytes are encoded' => ["/a b/\xc3\xa9\t?\xff =\x7f", '/a%20b/%C3%A9%09?%FF%20=%7F'];
    }

    public function testSpacesAndTabsAroundAHeaderValueAreRemoved(): void
    {
        $request = new Request('GET', '/', [['X-Padded', " \t a\tb  c \t"], ['X-Blank', ' ']]);

        $this->assertSame([['X-Padded', "a\tb  c"], ['X-Blank', '']], $request->headers);
    }

    public function testHeaderLinesKeepTheirOrderCaseAndRepetitions(): void
    {
        $headers = [['X-B', '1'], ['x-a', '2'], ['X-B', '3'], ['123', '4'], ['X-A', '2']];

        $this->assertSame($headers, (new Request('GET', '/', $headers))->headers);
    }

    #[DataProvider('invalidHeadersProvider')]
    public function testAnInvalidHeaderLineIsRefused(mixed $line, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new Request('GET', '/', [['X-Valid', 'yes'], $line]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidHeadersProvider(): iterable
    {
        yield 'space in the name' => [['X A', '1'], 'name'];
        yield 'colon in the name' => [['X:A', '1'], 'name'];
        yield 'empty name' => [['', '1'], 'name'];
        yield 'line feed after the name' => [["X\n", '1'], 'name'];
        yield 'header injection in the value' => [['X', "1\r\nY: 2"], 'value of the header "X"'];
        yield 'carriage return in the value' => [['X', "1\r2"], 'value of the header "X"'];
        yield 'line feed at the end of the value' => [['X', "1\n"], 'value of the header "X"'];
        yield 'NUL in the value' => [['X', "1\0"], 'value of the header "X"'];
        yield 'one string' => ['X: 1', '[name, value]'];
        yield 'no value' => [['X'], '[name, value]'];
        yield 'too many values' => [['X', '1', '2'], '[name, value]'];
        yield 'name as a key' => [[
            'X' => '1',
        ], '[name, value]'];
        yield 'value that is not a string' => [['X', 1], '[name, value]'];
        yield 'name that is not a string' => [[1, 'X'], '[name, value]'];
    }

    public function testHeadersGivenAsAMapAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[name, value]');

        new Request('GET', '/', [
            'X-One' => '1',
        ]);
    }

    public function testWithHeaderReplacesEveryLineOfThatNameWhateverItsCase(): void
    {
        $request = new Request('PUT', '/p', [['X-One', '1'], ['X-Two', '2'], ['x-one', '3']], 'body');
        $changed = $request->withHeader('X-ONE', ' 4 ');

        $this->assertSame([['X-Two', '2'], ['X-ONE', '4']], $changed->headers);
        $this->assertSame(['PUT', '/p', 'body'], [$changed->method, $changed->url, $changed->body]);
        $this->assertSame([['X-One', '1'], ['X-Two', '2'], ['x-one', '3']], $request->headers);
    }

    public function testWithAddedHeaderAddsALineAtTheEnd(): void
    {
        $request = new Request('PUT', '/p', [['X-One', '1'], ['X-Two', '2']], 'body');
        $changed = $request->withAddedHeader('x-one', '3');

        $this->assertSame([['X-One', '1'], ['X-Two', '2'], ['x-one', '3']], $changed->headers);
        $this->assertSame(['PUT', '/p', 'body'], [$changed->method, $changed->url, $changed->body]);
        $this->assertCount(2, $request->headers);
    }

    public function testWithoutHeaderRemovesEveryLineOfThatNameWhateverItsCase(): void
    {
        $request = new Request('PUT', '/p', [['X-One', '1'], ['X-Two', '2'], ['x-one', '3']], 'body');
        $changed = $request->withoutHeader('X-ONE');

        $this->assertSame([['X-Two', '2']], $changed->headers);
        $this->assertSame(['PUT', '/p', 'body'], [$changed->method, $changed->url, $changed->body]);
        $this->assertCount(3, $request->headers);
    }

    public function testHeadersAddedLaterAreValidatedToo(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Request('GET', '/'))->withAddedHeader('X', "1\r\nY: 2");
    }

    public function testHeadersAreFoundWhateverTheirCase(): void
    {
        $request = new Request('GET', '/', [['X-One', '1'], ['X-Two', ''], ['x-one', '3']]);

        $this->assertSame(['1', '3'], $request->getHeader('X-ONE'));
        $this->assertSame([], $request->getHeader('X-Three'));
        $this->assertTrue($request->hasHeader('x-two'));
        $this->assertFalse($request->hasHeader('X-Three'));
    }

    public function testWithBodyChangesOnlyTheBody(): void
    {
        $request = new Request('PUT', '/p', [['X-One', '1']], 'body');
        $changed = $request->withBody('other');

        $this->assertSame('other', $changed->body);
        $this->assertSame(['PUT', '/p', [['X-One', '1']]], [$changed->method, $changed->url, $changed->headers]);
        $this->assertSame('body', $request->body);
    }

    public function testAStreamIsKeptAsGiven(): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'content');
        fseek($stream, 3);

        $request = new Request('PUT', '/', [], $stream);

        $this->assertSame($stream, $request->body);
        $this->assertSame(3, ftell($stream));
    }

    #[DataProvider('invalidBodiesProvider')]
    public function testABodyThatIsNeitherAStringNorAStreamIsRefused(mixed $body, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($type . ' given');

        new Request('POST', '/', [], $body);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidBodiesProvider(): iterable
    {
        $closed = fopen('php://memory', 'r+');
        fclose($closed);

        yield 'array' => [['a'], 'array'];
        yield 'object' => [new stdClass(), 'stdClass'];
        yield 'null' => [null, 'null'];
        yield 'closed stream' => [$closed, 'resource (closed)'];
        yield 'other resource' => [stream_context_create(), 'resource (stream-context)'];
    }
}
