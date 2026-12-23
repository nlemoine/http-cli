<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\RequestOptionsBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What PHP itself reads in the Authorization header. The expected values are those of "php -S" and php-cgi, which set
 * neither AUTH_TYPE nor REMOTE_USER: only a web server that checks the credentials does.
 */
final class ClientAuthorizationTest extends AbstractHttpCliTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestFile('index', '<?php
            $names = ["HTTP_AUTHORIZATION", "PHP_AUTH_USER", "PHP_AUTH_PW", "PHP_AUTH_DIGEST", "AUTH_TYPE", "REMOTE_USER", "HTTP_PHP_AUTH_USER", "HTTP_PHP_AUTH_PW"];
            echo serialize(array_filter(array_combine($names, array_map(fn ($name) => $_SERVER[$name] ?? null, $names)), is_string(...)));
        ');
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function authorizationProvider(): iterable
    {
        yield 'basic' => ['Basic ' . base64_encode('user:pa:ss'), [
            'PHP_AUTH_USER' => 'user',
            'PHP_AUTH_PW' => 'pa:ss',
        ]];
        yield 'basic, any case' => ['bASIC ' . base64_encode('user:pass'), [
            'PHP_AUTH_USER' => 'user',
            'PHP_AUTH_PW' => 'pass',
        ]];
        yield 'basic, not ASCII' => ['Basic ' . base64_encode('é:ü'), [
            'PHP_AUTH_USER' => 'é',
            'PHP_AUTH_PW' => 'ü',
        ]];
        yield 'basic, no password' => ['Basic ' . base64_encode('user:'), [
            'PHP_AUTH_USER' => 'user',
        ]];
        yield 'basic, no user' => ['Basic ' . base64_encode(':pass'), [
            'PHP_AUTH_USER' => '',
            'PHP_AUTH_PW' => 'pass',
        ]];
        yield 'basic, characters that are not base64' => ['Basic dT pw!!', [
            'PHP_AUTH_USER' => 'u',
            'PHP_AUTH_PW' => 'p',
        ]];
        yield 'basic, null byte in the password' => ['Basic ' . base64_encode("u:p\0y"), [
            'PHP_AUTH_USER' => 'u',
            'PHP_AUTH_PW' => 'p',
        ]];
        yield 'basic, null byte in the user' => ['Basic ' . base64_encode("u\0x:p"), []];
        yield 'basic, no colon' => ['Basic ' . base64_encode('user'), []];
        yield 'basic, nothing after' => ['Basic', []];
        yield 'basic, no space' => ['Basic' . base64_encode('user:pass'), []];
        yield 'digest' => ['Digest username="user", realm="site"', [
            'PHP_AUTH_DIGEST' => 'username="user", realm="site"',
        ]];
        yield 'digest, any case' => ['digest a=b', [
            'PHP_AUTH_DIGEST' => 'a=b',
        ]];
        yield 'digest, nothing after' => ['Digest', []];
        yield 'bearer' => ['Bearer token', []];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('authorizationProvider')]
    public function testAuthorizationHeader(string $value, array $expected): void
    {
        $expected = [
            'HTTP_AUTHORIZATION' => $value,
            ...$expected,
        ];

        $this->assertSame($expected, $this->send(RequestOptions::create()->header('Authorization', $value)));
        $this->assertSame($expected, $this->send(RequestOptions::create()->header('authorization', $value)));
    }

    public function testOptions(): void
    {
        $this->assertSame([
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('user:pass'),
            'PHP_AUTH_USER' => 'user',
            'PHP_AUTH_PW' => 'pass',
        ], $this->send(RequestOptions::create()->basicAuth('user', 'pass')));

        $this->assertSame([
            'HTTP_AUTHORIZATION' => 'Bearer token',
        ], $this->send(RequestOptions::create()->bearerToken('token')));

        $this->assertSame([], $this->send(RequestOptions::create()));
    }

    public function testHeaderWinsOverTheCredentialsOfTheUrl(): void
    {
        $this->assertSame([
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('user:pass'),
            'PHP_AUTH_USER' => 'user',
            'PHP_AUTH_PW' => 'pass',
        ], $this->send(RequestOptions::create(), 'http://user:pass@localhost/'));

        $this->assertSame([
            'HTTP_AUTHORIZATION' => 'Bearer token',
        ], $this->send(RequestOptions::create()->header('Authorization', 'Bearer token'), 'http://user:pass@localhost/'));
    }

    /**
     * @return array<string, string>
     */
    private function send(RequestOptionsBuilder $options, string $url = 'http://localhost/'): array
    {
        $response = (new Client($this->testDocumentRoot))->request('GET', $url, $options->build());

        /** @var array<string, string> */
        return unserialize($response->getContent());
    }
}
