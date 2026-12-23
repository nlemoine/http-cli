<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\RequestOptionsBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The cookies of a request. The expected values are those of "php -S" and php-cgi for the same Cookie header.
 */
final class ClientCookieHeaderTest extends AbstractHttpCliTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestFile('index', '<?php echo json_encode([
            "cookie" => $_COOKIE,
            "request" => $_REQUEST,
            "header" => $_SERVER["HTTP_COOKIE"] ?? null,
        ]);');
    }

    /**
     * @return iterable<string, array{string, array<mixed>}>
     */
    public static function cookieHeaderProvider(): iterable
    {
        yield 'several cookies' => ['a=1; b=2;c=3', [
            'a' => '1',
            'b' => '2',
            'c' => '3',
        ]];
        yield 'values are URL-decoded once, a plus sign stays' => ['a=%20x+y; b=x%2By; c=%2541; d=%ZZ', [
            'a' => ' x+y',
            'b' => 'x+y',
            'c' => '%41',
            'd' => '%ZZ',
        ]];
        yield 'names are changed but not decoded' => ['a.b=1; c d=2; e%5Bf%5D=3; g%2Eh=4; z[=5', [
            'a_b' => '1',
            'c_d' => '2',
            'e%5Bf%5D' => '3',
            'g%2Eh' => '4',
            'z_' => '5',
        ]];
        yield 'arrays' => ['a[b]=c; a[d]=e; l[]=1; l[]=2', [
            'a' => [
                'b' => 'c',
                'd' => 'e',
            ],
            'l' => ['1', '2'],
        ]];
        yield 'spaces before a name' => ["a=1; \t\f\vb=2", [
            'a' => '1',
            'b' => '2',
        ]];
        yield 'first value of a repeated name' => ['a=1; a=2; a.b=1; a_b=2', [
            'a' => '1',
            'a_b' => '1',
        ]];
        yield 'last value of a repeated array key' => ['a[b]=1; a[b]=2', [
            'a' => [
                'b' => '2',
            ],
        ]];
        yield 'array after a value' => ['a=1; a[b]=2; a=3', [
            'a' => [
                'b' => '2',
            ],
        ]];
        yield 'value after an array' => ['a[b]=2; a=1', [
            'a' => [
                'b' => '2',
            ],
        ]];
        yield 'spaces' => ['a = 1; b= 2 ;c=3', [
            'a_' => ' 1',
            'b' => ' 2 ',
            'c' => '3',
        ]];
        yield 'no value, no name' => ['flag; =x; ; d=', [
            'flag' => '',
            'd' => '',
        ]];
        yield 'names that would become reserved' => ['__Host-a=1; ..Host-b=2; __Secure-c=3', [
            '__Host-a' => '1',
            '__Secure-c' => '3',
        ]];
        yield 'other separators' => ['a=b=c&d=1; e="x, y"', [
            'a' => 'b=c&d=1',
            'e' => '"x, y"',
        ]];
        yield 'empty' => ['', []];
    }

    /**
     * @param array<mixed> $expected
     */
    #[DataProvider('cookieHeaderProvider')]
    public function testCookieHeaderFillsCookie(string $header, array $expected): void
    {
        $this->assertSame([
            'cookie' => $expected,
            'request' => $expected,
            'header' => $header,
        ], $this->send(RequestOptions::create()->header('Cookie', $header)));
    }

    public function testNameOfTheHeaderInAnyCase(): void
    {
        $this->assertSame([
            'a' => '1',
        ], $this->send(RequestOptions::create()->header('cookie', 'a=1'))['cookie']);
    }

    /**
     * @return iterable<string, array{array<mixed>, string, array<mixed>}>
     */
    public static function cookiesOptionProvider(): iterable
    {
        yield 'usual' => [[
            'a' => '1',
            'b' => '2',
        ], 'a=1; b=2', [
            'a' => '1',
            'b' => '2',
        ]];
        yield 'special characters' => [[
            'a' => 'x y+z; é=%41&"',
        ], 'a=x%20y%2Bz%3B%20%C3%A9%3D%2541%26%22', [
            'a' => 'x y+z; é=%41&"',
        ]];
        yield 'array' => [[
            'a' => [
                'b' => '1',
                'c' => ['2', '3'],
            ],
        ], 'a[b]=1; a[c][0]=2; a[c][1]=3', [
            'a' => [
                'b' => '1',
                'c' => ['2', '3'],
            ],
        ]];
        yield 'changed name' => [[
            'a.b' => '1',
        ], 'a.b=1', [
            'a_b' => '1',
        ]];
    }

    /**
     * @param array<string, string> $cookies
     * @param array<mixed> $expected
     */
    #[DataProvider('cookiesOptionProvider')]
    public function testCookiesOptionSetsTheHeader(array $cookies, string $header, array $expected): void
    {
        $this->assertSame([
            'cookie' => $expected,
            'request' => $expected,
            'header' => $header,
        ], $this->send(RequestOptions::create()->cookies($cookies)));
    }

    public function testCookiesOptionWinsOverTheHeader(): void
    {
        $received = $this->send(
            RequestOptions::create()
                ->header('cookie', 'a=header; b=header; c[x]=header; c[y]=header')
                ->cookies([
                    'a' => 'option',
                    'c' => [
                        'x' => 'option',
                        'z' => 'option',
                    ],
                ])
        );

        // PHP keeps the first value of a name, and the last one inside an array
        $this->assertSame([
            'a' => 'option',
            'c' => [
                'x' => 'header',
                'z' => 'option',
                'y' => 'header',
            ],
            'b' => 'header',
        ], $received['cookie']);
        $this->assertSame('a=option; c[x]=option; c[z]=option; a=header; b=header; c[x]=header; c[y]=header', $received['header']);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function emptyCookiesProvider(): iterable
    {
        yield 'null' => [[
            'a' => null,
        ]];
        yield 'empty array' => [[
            'a' => [],
        ]];
    }

    /**
     * @param array<string, string> $cookies
     */
    #[DataProvider('emptyCookiesProvider')]
    public function testCookiesOptionWithoutAValue(array $cookies): void
    {
        $this->assertSame([
            'cookie' => [],
            'request' => [],
            'header' => null,
        ], $this->send(RequestOptions::create()->cookies($cookies)));
        $this->assertSame('b=1', $this->send(RequestOptions::create()->cookies($cookies)->header('Cookie', 'b=1'))['header']);
    }

    public function testNoCookie(): void
    {
        $this->assertSame([
            'cookie' => [],
            'request' => [],
            'header' => null,
        ], $this->send(RequestOptions::create()));
    }

    public function testSessionIdOfTheHeaderIsUsed(): void
    {
        $this->createTestFile('session', '<?php session_start(); echo session_id();');

        $response = (new Client($this->testDocumentRoot))->request(
            'GET',
            'http://localhost/session.php',
            RequestOptions::create()->header('Cookie', session_name() . '=chosen')->build()
        );

        $this->assertSame('chosen', $response->getContent());
    }

    /**
     * @return array{cookie: array<mixed>, request: array<mixed>, header: string|null}
     */
    private function send(RequestOptionsBuilder $options): array
    {
        $response = (new Client($this->testDocumentRoot, phpExecutable: $this->phpWithIni('-d request_order=C')))
            ->request('GET', 'http://localhost/', $options->build());

        /** @var array{cookie: array<mixed>, request: array<mixed>, header: string|null} */
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
