<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Request;

use InvalidArgumentException;
use n5s\HttpCli\Request\Url;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class UrlTest extends TestCase
{
    /**
     * @param array{string, ?string, string, ?int, string, ?string} $expected
     */
    #[DataProvider('urlsProvider')]
    public function testParse(string $url, array $expected): void
    {
        $parsed = Url::parse($url);

        $this->assertSame($expected, [
            $parsed->scheme,
            $parsed->userInfo,
            $parsed->host,
            $parsed->port,
            $parsed->path,
            $parsed->query,
        ]);
    }

    /**
     * @return iterable<string, array{string, array{string, ?string, string, ?int, string, ?string}}>
     */
    public static function urlsProvider(): iterable
    {
        yield 'every part' => ['http://u:p@example.com:8080/a/b?c=d#e', ['http', 'u:p', 'example.com', 8080, '/a/b', 'c=d']];
        yield 'host only' => ['https://example.com', ['https', null, 'example.com', null, '/', null]];
        yield 'no path but a query' => ['http://h?a=1', ['http', null, 'h', null, '/', 'a=1']];
        yield 'no path but a fragment' => ['http://h#f', ['http', null, 'h', null, '/', null]];
        yield 'scheme and host in uppercase' => ['HTTPS://Example.COM/A', ['https', null, 'example.com', null, '/A', null]];
        yield 'empty port' => ['http://h:/a', ['http', null, 'h', null, '/a', null]];
        yield 'highest port' => ['http://h:65535', ['http', null, 'h', 65535, '/', null]];
        yield 'IPv6 address' => ['http://[::1]:8080/a', ['http', null, '[::1]', 8080, '/a', null]];
        yield 'at sign in the password' => ['http://u:p@ss@h/a', ['http', 'u:p@ss', 'h', null, '/a', null]];
        yield 'empty user' => ['http://@h/a', ['http', '', 'h', null, '/a', null]];
        yield 'at sign in the path' => ['http://h/a@b', ['http', null, 'h', null, '/a@b', null]];
        yield 'at sign in the query' => ['http://h?a@b', ['http', null, 'h', null, '/', 'a@b']];
        yield 'path only' => ['/a/b?c', ['http', null, 'localhost', null, '/a/b', 'c']];
        yield 'path only with a fragment' => ['/a#b?c', ['http', null, 'localhost', null, '/a', null]];
        yield 'path only starting with two slashes' => ['//a//b', ['http', null, 'localhost', null, '//a//b', null]];
        yield 'empty query' => ['/a?', ['http', null, 'localhost', null, '/a', '']];
        yield 'question mark in the query' => ['/a?b?c', ['http', null, 'localhost', null, '/a', 'b?c']];
        yield 'URL in the query' => ['/a?u=http://h:1/b', ['http', null, 'localhost', null, '/a', 'u=http://h:1/b']];
        yield 'nothing decoded nor encoded' => ["/%2e%2E/a b/\xff?%20=\t", ['http', null, 'localhost', null, "/%2e%2E/a b/\xff", "%20=\t"]];
    }

    #[DataProvider('invalidUrlsProvider')]
    public function testAnInvalidUrlIsRefused(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        Url::parse($url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUrlsProvider(): iterable
    {
        yield 'scheme only' => ['http://'];
        yield 'no host' => ['http:///a'];
        yield 'user without a host' => ['http://u@/a'];
        yield 'one slash' => ['http:/a'];
        yield 'query only' => ['?a=1'];
        yield 'scheme inside' => ['xhttp://h/'];
        yield 'port too high' => ['http://h:65536/'];
        yield 'port that is not a number' => ['http://h:8o/'];
        yield 'space in the host' => ['http://a b/'];
        yield 'DEL in the host' => ["http://a\x7F/"];
        yield 'brackets around a name' => ['http://[h]/'];
        yield 'CR' => ["http://h/\r"];
        yield 'LF' => ["http://h/\n"];
        yield 'LF after the host' => ["http://h\n"];
        yield 'NUL' => ["http://h/\0"];
        yield 'LF in the fragment' => ["/a#\n"];
    }

    #[TestWith(['http://h/', null])]
    #[TestWith(['http://u:p@h/', 'u:p'])]
    #[TestWith(['http://u@h/', 'u:'])]
    #[TestWith(['http://u:@h/', 'u:'])]
    #[TestWith(['http://u%40x:p%3A+%20q@h/', 'u@x:p:+ q'])]
    public function testGetAuthorization(string $url, ?string $credentials): void
    {
        $expected = $credentials === null ? null : 'Basic ' . base64_encode($credentials);

        $this->assertSame($expected, Url::parse($url)->getAuthorization());
    }
}
