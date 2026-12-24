<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Server\ServerParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ServerParamsTest extends TestCase
{
    /**
     * @param array<string, string|null> $expected Only what differs from a GET of http://localhost/
     */
    #[DataProvider('requestsProvider')]
    public function testFromRequest(Request $request, Script $script, array $expected): void
    {
        $this->assertSame([
            ...[
                'REQUEST_METHOD' => 'GET',
                'REQUEST_SCHEME' => 'http',
                'HTTPS' => null,
                'SERVER_NAME' => 'localhost',
                'SERVER_PORT' => '80',
                'DOCUMENT_ROOT' => '/srv/public',
                'SCRIPT_NAME' => '/index.php',
                'SCRIPT_FILENAME' => '/srv/public/index.php',
                'PATH_INFO' => null,
                'PATH_TRANSLATED' => null,
                'PHP_SELF' => '/index.php',
                'HTTP_CONTENT_TYPE' => null,
                'HTTP_CONTENT_LENGTH' => null,
            ],
            ...$expected,
        ], ServerParams::fromRequest($request, $script, '/srv/public'));
    }

    /**
     * @return iterable<string, array{Request, Script, array<string, string|null>}>
     */
    public static function requestsProvider(): iterable
    {
        // The real path is only the file to run: the script never sees it
        $index = new Script('/releases/1/public/index.php', '/index.php');

        yield 'root' => [new Request('GET', '/'), $index, []];
        yield 'http URL with a query' => [new Request('GET', 'http://example.com/a?b'), $index, [
            'SERVER_NAME' => 'example.com',
        ]];
        yield 'https URL' => [new Request('GET', 'https://example.com'), $index, [
            'REQUEST_SCHEME' => 'https',
            'HTTPS' => 'on',
            'SERVER_NAME' => 'example.com',
            'SERVER_PORT' => '443',
        ]];
        yield 'https URL with a port' => [new Request('GET', 'https://example.com:8443/'), $index, [
            'REQUEST_SCHEME' => 'https',
            'HTTPS' => 'on',
            'SERVER_NAME' => 'example.com',
            'SERVER_PORT' => '8443',
        ]];
        yield 'http URL with the port of https' => [new Request('GET', 'http://u:p@Example.com.:443/'), $index, [
            'SERVER_NAME' => 'example.com',
            'SERVER_PORT' => '443',
        ]];
        yield 'IPv6 address' => [new Request('GET', 'http://[::1]:80/'), $index, [
            'SERVER_NAME' => '[::1]',
        ]];
        yield 'Host header that differs from the URL' => [
            new Request('GET', 'http://example.com/', [['Host', 'other.example:81']]),
            $index,
            [
                'SERVER_NAME' => 'example.com',
            ],
        ];
        yield 'path info' => [
            new Request('GET', '/sub/a%20b.php/c%20d/?e=1'),
            new Script('/srv/public/sub/a b.php', '/sub/a b.php', '/c d/'),
            [
                'SCRIPT_NAME' => '/sub/a b.php',
                'SCRIPT_FILENAME' => '/srv/public/sub/a b.php',
                'PATH_INFO' => '/c d/',
                'PATH_TRANSLATED' => '/srv/public/c d/',
                'PHP_SELF' => '/sub/a b.php/c d/',
            ],
        ];
        yield 'method the server knows' => [new Request('PROPFIND', '/'), $index, [
            'REQUEST_METHOD' => 'PROPFIND',
        ]];
        yield 'method the server does not know' => [new Request('get', '/'), $index, [
            'REQUEST_METHOD' => 'get',
        ]];
    }

    public function testTheParamsOfTheRequestWinOverTheOnesOfTheClientWhichWinOverTheComputedOnes(): void
    {
        $params = ServerParams::fromRequest(
            new Request('GET', '/'),
            new Script('/srv/index.php', '/index.php'),
            '/srv',
            [
                'SERVER_NAME' => null,
                'SERVER_PORT' => '81',
                'REMOTE_ADDR' => '192.0.2.1',
                'APP_ENV' => null,
                '123' => 'client',
            ],
            [
                'SERVER_PORT' => '82',
                'REMOTE_ADDR' => null,
                'APP_ENV' => 'test',
                '123' => 'request',
            ],
        );

        $this->assertNull($params['SERVER_NAME']);
        $this->assertSame('82', $params['SERVER_PORT']);
        $this->assertNull($params['REMOTE_ADDR']);
        $this->assertSame('test', $params['APP_ENV']);
        $this->assertSame('request', $params['123']);
        $this->assertSame('/index.php', $params['SCRIPT_NAME']);
        $this->assertCount(16, $params);
    }

    #[TestWith(['/'])]
    #[TestWith(['C:\\'])]
    public function testTheRootOfAFilesystemKeepsItsSeparator(string $documentRoot): void
    {
        $params = ServerParams::fromRequest(new Request('GET', '/a.php/b'), new Script('/a.php', '/a.php', '/b'), $documentRoot);

        $this->assertSame($documentRoot, $params['DOCUMENT_ROOT']);
        $this->assertSame(rtrim($documentRoot, '/\\') . '/a.php', $params['SCRIPT_FILENAME']);
        $this->assertSame(rtrim($documentRoot, '/\\') . '/b', $params['PATH_TRANSLATED']);
    }

    /**
     * @param array<string, string|null> $serverParams
     * @param array<string, string|null> $expected Only what differs from a GET of http://localhost/, null for nothing
     */
    #[DataProvider('provideCgiVariables')]
    public function testToCgi(Request $request, array $serverParams, array $expected): void
    {
        $params = ServerParams::toCgi($request, new Script('/releases/1/index.php', '/index.php'), '/srv/public', $serverParams);

        ksort($params);
        $expected = array_filter([
            ...[
                'GATEWAY_INTERFACE' => 'CGI/1.1',
                'HTTP_HOST' => 'localhost',
                'QUERY_STRING' => '',
                'REMOTE_ADDR' => '127.0.0.1',
                'REMOTE_PORT' => '0',
                'REQUEST_URI' => '/',
                'SCRIPT_FILENAME' => '/srv/public/index.php',
                'SERVER_ADDR' => '127.0.0.1',
                'SERVER_PROTOCOL' => 'HTTP/1.1',
                'SERVER_SOFTWARE' => 'n5s/http-cli',
            ],
            ...$expected,
        ], is_string(...));
        ksort($expected);
        $this->assertSame($expected, $params);
    }

    /**
     * @return iterable<string, array{Request, array<string, string|null>, array<string, string|null>}>
     */
    public static function provideCgiVariables(): iterable
    {
        yield 'nothing' => [new Request('GET', '/'), [], []];
        yield 'URL' => [new Request('GET', 'http://example.com:81/a%20b/é?c=%20&d#e'), [], [
            'HTTP_HOST' => 'example.com:81',
            'REQUEST_URI' => '/a%20b/%C3%A9?c=%20&d',
            'QUERY_STRING' => 'c=%20&d',
        ]];
        yield 'bytes of the query that are encoded in the target' => [new Request('GET', '/?é b'), [], [
            'REQUEST_URI' => '/?%C3%A9%20b',
            'QUERY_STRING' => '%C3%A9%20b',
        ]];
        yield 'headers' => [new Request('GET', 'http://example.com/', [['host', 'other'], ['X-a', '1'], ['Cookie', 'a=1'], ['x-A', '2'], ['cookie', 'b=2'], ['Content-type', 'text/plain'], ['X-Empty', '']]), [], [
            'HTTP_HOST' => 'other',
            'HTTP_X_A' => '1, 2',
            'HTTP_COOKIE' => 'a=1, b=2',
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_X_EMPTY' => '',
        ]];
        yield 'headers about the transfer' => [new Request('POST', '/', [['Content-Length', '9'], ['Transfer-Encoding', 'chunked'], ['Expect', '100-continue']], 'a'), [], []];
        // HTTP clients take the variable for their configuration
        yield 'proxy' => [new Request('GET', '/', [['Proxy', 'http://evil'], ['PROXY', 'http://evil']]), [
            'HTTP_PROXY' => 'http://evil',
        ], []];
        // They would replace X-Forwarded-For
        yield 'names that Apache drops' => [new Request('GET', '/', [['X_Forwarded_For', '1'], ['X.Forwarded.For', '2'], ['X-Forwarded~For', '3']]), [], []];
        yield 'names of variables' => [new Request('GET', '/', [['PHP-VALUE', 'a=1'], ['Script-Filename', '/etc/passwd'], ['Redirect-Url', '/a']]), [], [
            'HTTP_PHP_VALUE' => 'a=1',
            'HTTP_SCRIPT_FILENAME' => '/etc/passwd',
            'HTTP_REDIRECT_URL' => '/a',
        ]];
        yield 'server params' => [new Request('GET', '/', [['X-A', '1'], ['X-B', '1']]), [
            'HTTP_X_A' => null,
            'HTTP_X_B' => '2',
            'REMOTE_ADDR' => '192.0.2.1',
            'SERVER_ADDR' => null,
            'APP_ENV' => 'test',
        ], [
            'HTTP_X_B' => '2',
            'REMOTE_ADDR' => '192.0.2.1',
            'SERVER_ADDR' => null,
            'APP_ENV' => 'test',
        ]];
        yield 'path of the script' => [new Request('GET', '/'), [
            'SCRIPT_FILENAME' => '/srv/public/index.php',
        ], []];
        yield 'real path of the script' => [new Request('GET', '/'), [
            'SCRIPT_FILENAME' => '/releases/1/index.php',
        ], [
            'SCRIPT_FILENAME' => '/releases/1/index.php',
        ]];
    }

    /**
     * PHP reads them as orders: another file to run, or settings.
     */
    #[TestWith(['SCRIPT_FILENAME', '/srv/public/other.php'])]
    #[TestWith(['SCRIPT_FILENAME', ''])]
    #[TestWith(['SCRIPT_FILENAME', null])]
    #[TestWith(['PHP_VALUE', 'memory_limit=1G'])]
    #[TestWith(['PHP_ADMIN_VALUE', 'memory_limit=1G'])]
    #[TestWith(['REDIRECT_URL', '/index.php'])]
    public function testToCgiRefusesWhatChangesTheScriptOrPhp(string $name, ?string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($name);

        ServerParams::toCgi(new Request('GET', '/'), new Script('/srv/public/index.php', '/index.php'), '/srv/public', [
            $name => $value,
        ]);
    }

    public function testToCgiRefusesAValueThatIsNotAString(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The server parameter "A" must be a string or null, int given.');

        // @phpstan-ignore argument.type (the type is not checked at runtime)
        ServerParams::toCgi(new Request('GET', '/'), new Script('/srv/public/index.php', '/index.php'), '/srv/public', [
            'A' => 1,
        ]);
    }

    public function testToCgiWithTheRootOfAFilesystem(): void
    {
        $request = new Request('GET', '/');
        $script = new Script('/index.php', '/index.php');

        $params = ServerParams::toCgi($request, $script, '/', ServerParams::fromRequest($request, $script, '/'));

        $this->assertSame(['/index.php', '/'], [$params['SCRIPT_FILENAME'], $params['DOCUMENT_ROOT']]);
    }
}
