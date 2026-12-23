<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Server\ServerParams;
use PHPUnit\Framework\Attributes\DataProvider;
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
                'REQUEST_URI' => '/',
                'QUERY_STRING' => '',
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
            'REQUEST_URI' => '/a?b',
            'QUERY_STRING' => 'b',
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
        yield 'empty query' => [new Request('GET', 'http://localhost/a?#f'), $index, [
            'REQUEST_URI' => '/a?',
        ]];
        yield 'path info' => [
            new Request('GET', '/sub/a%20b.php/c%20d/?e=1'),
            new Script('/srv/public/sub/a b.php', '/sub/a b.php', '/c d/'),
            [
                'REQUEST_URI' => '/sub/a%20b.php/c%20d/?e=1',
                'QUERY_STRING' => 'e=1',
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
        $this->assertCount(18, $params);
    }

    public function testTheQueryStringIsTheOneOfTheTarget(): void
    {
        $params = ServerParams::fromRequest(new Request('GET', '/a?b c=é?d'), new Script('/a.php', '/a.php'), '');

        $this->assertSame('/a?b%20c=%C3%A9?d', $params['REQUEST_URI']);
        $this->assertSame('b%20c=%C3%A9?d', $params['QUERY_STRING']);
    }
}
