<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\Symfony;

use n5s\HttpCli\Bridge\Symfony\CliClient;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\Exception\RedirectionException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The expected results are the ones of the clients of Symfony with a web server, except for the redirects to another
 * host: they are not followed here.
 */
final class CliClientRedirectTest extends AbstractHttpCliTestCase
{
    private const array FORM = [
        'headers' => [
            'Content-Type' => 'text/x-test',
            'X-Kept' => 'yes',
        ],
        'body' => 'a=1',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Redirects to the "to" parameter, or describes the request
        $this->createTestFile('index', <<<'PHP'
            <?php
            foreach ((array) ($_GET['cookies'] ?? []) as $cookie) {
                header('Set-Cookie: ' . $cookie, false);
            }

            if (isset($_GET['loop'])) {
                header('Location: ?loop=' . ($_GET['loop'] + 1));
                exit('loop');
            }

            if (isset($_GET['to'])) {
                foreach ((array) $_GET['to'] as $location) {
                    header('Location: ' . $location, false);
                }

                http_response_code((int) ($_GET['status'] ?? 302));
                exit('redirected');
            }

            header('Content-Type: application/json');
            echo json_encode([
                'method' => $_SERVER['REQUEST_METHOD'],
                'uri' => $_SERVER['REQUEST_URI'],
                'host' => $_SERVER['HTTP_HOST'],
                'type' => $_SERVER['CONTENT_TYPE'] ?? null,
                'kept' => $_SERVER['HTTP_X_KEPT'] ?? null,
                'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
                'cookie' => $_SERVER['HTTP_COOKIE'] ?? null,
                'input' => file_get_contents('php://input'),
            ]);
            PHP);
    }

    /**
     * @param list<string> $locations
     */
    #[DataProvider('redirectUrlProvider')]
    public function testRedirectUrlIsTheResolvedLocation(array $locations, ?string $expected, string $url = 'http://localhost/dir/page?a=1'): void
    {
        $response = $this->requestRedirect($locations, 302, $url);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($expected, $response->getInfo('redirect_url'));
        $this->assertSame($expected, $response->getInfo()['redirect_url']);
        // Nothing is followed
        $this->assertSame($url, $response->getInfo('url'));
        $this->assertSame(0, $response->getInfo('redirect_count'));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string|null, 2?: string}>
     */
    public static function redirectUrlProvider(): iterable
    {
        yield 'absolute URL' => [['https://other.test/'], 'https://other.test/'];
        yield 'absolute URL without a path' => [['https://other.test'], 'https://other.test/'];
        yield 'other host, same scheme' => [['//other.test/p'], 'http://other.test/p'];
        yield 'absolute path' => [['/new?x=1'], 'http://localhost/new?x=1'];
        yield 'relative path' => [['next'], 'http://localhost/dir/next'];
        yield 'parent directory' => [['../x'], 'http://localhost/x'];
        yield 'query only' => [['?b=2'], 'http://localhost/dir/page?b=2'];
        yield 'fragment only' => [['#top'], 'http://localhost/dir/page?a=1#top'];
        yield 'characters to encode' => [["/caf\u{e9} \u{e0}?"], 'http://localhost/caf%C3%A9%20%C3%A0'];
        yield 'path that PHP sees as empty' => [['0'], 'http://localhost/dir/0'];
        yield 'port of the request' => [['next'], 'http://localhost:8080/next', 'http://localhost:8080/page'];

        yield 'no location' => [[], null];
        yield 'empty location' => [[''], null];
        yield 'backslash' => [['\\\\other.test/'], null];
        yield 'scheme that is not HTTP' => [['mailto:me@other.test'], null];
        yield 'malformed URL' => [['http://'], null];

        yield 'first of several locations' => [['first', 'second'], 'http://localhost/dir/first'];
        yield 'empty location before another one' => [['', 'second'], 'http://localhost/dir/second'];
    }

    #[DataProvider('redirectUrlStatusProvider')]
    public function testRedirectUrlDependsOnTheStatus(int $status, ?string $expected): void
    {
        $response = $this->requestRedirect(['/new'], $status);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['/new'], $response->getHeaders(false)['location']);
        $this->assertSame($expected, $response->getInfo('redirect_url'));
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function redirectUrlStatusProvider(): iterable
    {
        foreach ([300, 301, 302, 303, 304, 307, 308, 399] as $status) {
            yield (string) $status => [$status, 'http://localhost/new'];
        }

        foreach ([200, 201, 400, 503] as $status) {
            yield (string) $status => [$status, null];
        }
    }

    public function testRedirectUrlIsResolvedAgainstTheUrlBuiltFromTheOptions(): void
    {
        $response = $this->requestRedirect(['#top'], 302, 'page', [
            'base_uri' => 'http://example.test/dir/',
            'query' => [
                'a' => '1',
            ],
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://example.test/dir/page?a=1#top', $response->getInfo('redirect_url'));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string|null> $expected
     */
    #[DataProvider('provideFollowedRequests')]
    public function testTheRequestThatFollows(string $method, int $status, array $options, array $expected): void
    {
        $response = $this->createClient()->request($method, 'http://localhost/a/b?status=' . $status . '&to=/target', $options);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'method' => 'GET',
            'uri' => '/target',
            'host' => 'localhost',
            'type' => null,
            'kept' => null,
            'authorization' => null,
            'cookie' => null,
            'input' => '',
            ...$expected,
        ], $response->toArray());
        $this->assertSame($expected['method'] ?? 'GET', $response->getInfo('http_method'));
    }

    /**
     * @return iterable<string, array{string, int, array<string, mixed>, array<string, string|null>}>
     */
    public static function provideFollowedRequests(): iterable
    {
        foreach ([300, 304, 308, 399] as $status) {
            yield 'GET ' . $status => ['GET', $status, [], []];
        }

        foreach ([['POST', 301], ['POST', 302], ['POST', 303], ['PUT', 303], ['DELETE', 303]] as [$method, $status]) {
            yield $method . ' ' . $status => [$method, $status, self::FORM, [
                'kept' => 'yes',
            ]];
        }

        // The curl client sends the headers of the body, but not the body, for the first two
        foreach ([['PUT', 301], ['PATCH', 302], ['POST', 307], ['POST', 308], ['PUT', 307]] as [$method, $status]) {
            yield $method . ' ' . $status => [$method, $status, self::FORM, [
                'method' => $method,
                'type' => 'text/x-test',
                'kept' => 'yes',
                'input' => 'a=1',
            ]];
        }

        yield 'body that can only be read once' => ['POST', 307, [
            'body' => (static function (): \Generator {
                yield 'a=';
                yield '1';
            })(),
        ], [
            'method' => 'POST',
            'type' => 'application/x-www-form-urlencoded',
            'input' => 'a=1',
        ]];
    }

    public function testHeadStaysHead(): void
    {
        $response = $this->createClient()->request('HEAD', 'http://localhost/?status=303&to=/target');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertSame('HEAD', $response->getInfo('http_method'));
        $this->assertSame(1, $response->getInfo('redirect_count'));
    }

    #[DataProvider('provideTargets')]
    public function testOnlyTheSameHostIsFollowed(string $url, string $location, bool $isFollowed): void
    {
        $response = $this->createClient()->request('GET', $url . '/?to=' . rawurlencode($location));

        $this->assertSame($isFollowed ? 200 : 302, $response->getStatusCode());
        $this->assertSame($isFollowed ? $location : $url . '/?to=' . rawurlencode($location), $response->getInfo('url'));
        $this->assertSame($isFollowed ? null : $location, $response->getInfo('redirect_url'));
        $this->assertSame($isFollowed ? 1 : 0, $response->getInfo('redirect_count'));

        if ($isFollowed) {
            $this->assertSame(parse_url($location, PHP_URL_HOST) . (parse_url($location, PHP_URL_PORT) === null ? '' : ':' . parse_url($location, PHP_URL_PORT)), $response->toArray()['host']);
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideTargets(): iterable
    {
        yield 'same host' => ['http://example.com', 'http://example.com/a', true];
        yield 'http to https' => ['http://example.com', 'https://example.com/a', true];
        yield 'https to http' => ['https://example.com', 'http://example.com/a', true];
        yield 'same port' => ['http://example.com:8080', 'http://example.com:8080/a', true];
        yield 'http to https on the same port' => ['http://example.com:8080', 'https://example.com:8080/a', true];
        yield 'default port of the other scheme' => ['http://example.com', 'http://example.com:443/a', false];
        yield 'other port' => ['http://example.com', 'http://example.com:8080/a', false];
        yield 'from another port to the default one' => ['http://example.com:8080', 'https://example.com/a', false];
        yield 'subdomain' => ['http://example.com', 'http://www.example.com/a', false];
        yield 'other host' => ['http://example.com', 'http://other.test/a', false];
        yield 'host that starts the same way' => ['http://example.com', 'http://example.com.other.test/a', false];
    }

    #[TestWith(['http://[::1'])]
    #[TestWith(['http://[evil]/x'])]
    #[TestWith(['http://local host/x'])]
    public function testALocationThatIsNotAUrlIsNotFollowed(string $location): void
    {
        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'query' => [
                'to' => $location,
            ],
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('redirected', $response->getContent(false));
        $this->assertSame(0, $response->getInfo('redirect_count'));
        $this->assertNull($response->getInfo('redirect_url'));
    }

    public function testTheHostIsTheOneOfTheUrlAndNotOfTheHeader(): void
    {
        $response = $this->createClient()->request('GET', 'http://localhost/?to=http://example.com/a', [
            'headers' => [
                'Host' => 'example.com',
            ],
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://example.com/a', $response->getInfo('redirect_url'));
    }

    /**
     * @param list<string> $locations
     * @param array<string, string|null> $expected
     */
    #[DataProvider('provideCredentials')]
    public function testTheCredentialsStayOnTheFirstOrigin(array $locations, array $expected): void
    {
        $url = array_reduce(
            array_reverse($locations),
            static fn (?string $next, string $location): string => $location . ($next === null ? '' : '?to=' . rawurlencode($next))
        );

        $response = $this->createClient()->request('GET', 'http://localhost/?to=' . rawurlencode((string) $url), [
            'headers' => [
                'Authorization' => 'Bearer secret',
                'Cookie' => 'user=john',
                'Host' => 'example.com',
            ],
        ]);

        $this->assertSame($expected, array_intersect_key($response->toArray(), $expected));
        $this->assertSame(count($locations), $response->getInfo('redirect_count'));
    }

    /**
     * @return iterable<string, array{list<string>, array<string, string|null>}>
     */
    public static function provideCredentials(): iterable
    {
        $credentials = [
            'authorization' => 'Bearer secret',
            'cookie' => 'user=john',
        ];
        $none = [
            'authorization' => null,
            'cookie' => null,
        ];

        yield 'relative' => [['/a'], [
            'host' => 'example.com',
            ...$credentials,
        ]];
        yield 'same origin' => [['http://localhost/a'], [
            'host' => 'localhost',
            ...$credentials,
        ]];
        yield 'other scheme' => [['https://localhost/a'], [
            'host' => 'localhost',
            ...$none,
        ]];
        yield 'other scheme, then relative' => [['https://localhost/a', '/b'], $none];
        yield 'other scheme, then the first one' => [['https://localhost/a', 'http://localhost/b'], $credentials];
    }

    /**
     * As curl does. The information never has a password.
     */
    public function testTheUserOfALocationIsSent(): void
    {
        $response = $this->createClient()->request('GET', 'http://first:one@localhost/', [
            'query' => [
                'to' => 'http://us%40er:pa%3Ass@localhost/a',
            ],
        ]);

        $this->assertSame('Basic ' . base64_encode('us@er:pa:ss'), $response->toArray()['authorization']);
        $this->assertSame('http://localhost/a', $response->getInfo('url'));
    }

    /**
     * The curl client of Symfony, the default one, does it.
     *
     * @param list<string> $cookies
     */
    #[DataProvider('provideCookies')]
    public function testTheNextRequestHasTheCookiesOfTheResponse(array $cookies, ?string $expected, string $target = '/dir/target', ?string $cookie = null, string $origin = 'http://localhost'): void
    {
        $response = $this->createClient()->request('GET', $origin . '/dir/page', [
            'query' => [
                'to' => $target,
                'cookies' => $cookies,
            ],
            'headers' => $cookie === null ? [] : [
                'Cookie' => $cookie,
            ],
        ]);

        $this->assertSame($expected, $response->toArray()['cookie']);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string|null, 2?: string, 3?: string|null, 4?: string}>
     */
    public static function provideCookies(): iterable
    {
        yield 'value left encoded' => [['user=john%20doe; path=/; HttpOnly; SameSite=Lax', 'b=2'], 'b=2; user=john%20doe'];
        yield 'before the ones of the request' => [['user=new; path=/'], 'user=new; user=old', '/', 'user=old'];
        yield 'path of the target' => [['a=1; Path=/dir/target', 'b=2; path=/dir/', 'c=3; path=/di', 'd=4; path=/other'], 'a=1; b=2'];
        yield 'default path' => [['a=1'], null, '/other'];
        yield 'removed' => [['a=1', 'b=2', 'a=; Max-Age=0', 'b=deleted; expires=Thu, 01-Jan-1970 00:00:01 GMT'], null];
        yield 'not expired' => [['a=1; expires=Fri, 01-Jan-2100 00:00:00 GMT', 'b=2; Max-Age=60', 'c=3; expires=x'], 'a=1; b=2; c=3'];
        yield 'the longest path first' => [['a=1; path=/', 'a=2; path=/dir', 'a=3; path=/dir/target'], 'a=3; a=2; a=1'];
        yield 'date without a time zone' => [[
            'a=1; expires=' . gmdate('D, d M Y H:i:s', time() + 600),
            'b=2; expires=' . gmdate('D, d M Y H:i:s', time() - 600),
        ], 'a=1'];
        yield 'value with an equals sign' => [['a=YQ=='], 'a=YQ=='];
        yield 'secure, from http' => [['a=1; secure'], null, 'https://example.com/dir/target', null, 'http://example.com'];
        yield 'secure, to http' => [['a=1; secure'], null, 'http://example.com/dir/target', null, 'https://example.com'];
        yield 'secure, on https' => [['a=1; secure'], 'a=1', '/dir/target', null, 'https://example.com'];
        yield 'secure, on localhost' => [['a=1; secure'], 'a=1'];
        yield 'secure, on 127.0.0.1' => [['a=1; secure'], 'a=1', '/dir/target', null, 'http://127.0.0.1'];
        yield 'secure, on ::1' => [['a=1; secure'], 'a=1', '/dir/target', null, 'http://[::1]'];
        yield 'domain' => [['a=1; domain=.localhost', 'b=2; domain=other.test', 'c=3; domain=host'], 'a=1'];
        yield 'parent domain' => [['a=1; Domain=EXAMPLE.com', 'b=2; domain=com', 'c=3; domain=www.example.com'], 'a=1; c=3', '/dir/target', null, 'http://www.example.com'];
        yield 'without a name' => [['=1'], null];
    }

    public function testHttpDoesNotReplaceASecureCookie(): void
    {
        $url = 'https://example.com/?cookies[]=' . rawurlencode('a=good; secure')
            . '&to=' . rawurlencode('http://example.com/?cookies[]=' . rawurlencode('a=evil') . '&to=' . rawurlencode('https://example.com/target'));

        $this->assertSame('a=good', $this->createClient()->request('GET', $url)->toArray()['cookie']);
    }

    public function testCookiesGoFromOneRedirectToTheNextOnes(): void
    {
        $response = $this->createClient()->request('GET', 'http://localhost/?cookies[]=a%3D1&to=' . rawurlencode('/?cookies[]=b%3D2&to=/target'));

        $this->assertSame('a=1; b=2', $response->toArray()['cookie']);
    }

    public function testInfoOfAFollowedRedirect(): void
    {
        $url = 'http://localhost/a/b?to=' . rawurlencode('c?x=1#part');
        $response = $this->createClient()->request('GET', $url);
        $headers = $response->getHeaders();
        $info = $response->getInfo();

        $this->assertSame('/a/c?x=1', $response->toArray()['uri']);
        $this->assertSame('http://localhost/a/c?x=1#part', $info['url']);
        $this->assertSame($url, $info['original_url']);
        $this->assertSame(1, $info['redirect_count']);
        $this->assertNull($info['redirect_url']);
        $this->assertSame(200, $info['http_code']);
        // The headers of each response
        $this->assertSame(
            ['HTTP/1.1 302 Found', 'Location: c?x=1#part', 'HTTP/1.1 200 OK', 'Content-Type: application/json'],
            array_values(preg_grep('#^(HTTP/|Location:|Content-Type:)#', $info['response_headers']) ?: [])
        );
        $this->assertArrayNotHasKey('location', $headers);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideLimits')]
    public function testTheLastResponseIsARedirectWhenThereAreTooMany(array $options, int $expected): void
    {
        $response = $this->createClient()->request('GET', 'http://localhost/?loop=0', $options);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('loop', $response->getContent(false));
        $this->assertSame($expected, $response->getInfo('redirect_count'));
        $this->assertSame('http://localhost/?loop=' . $expected, $response->getInfo('url'));
        $this->assertSame('http://localhost/?loop=' . ($expected + 1), $response->getInfo('redirect_url'));

        $this->expectException(RedirectionException::class);

        $response->getContent();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function provideLimits(): iterable
    {
        yield 'default' => [[], 20];
        yield 'none' => [[
            'max_redirects' => 0,
        ], 0];
        yield 'negative' => [[
            'max_redirects' => -1,
        ], 0];
        yield 'two' => [[
            'max_redirects' => 2,
        ], 2];
        yield 'string' => [[
            'max_redirects' => '2',
        ], 2];
    }

    public function testTheDebugInfoHasTheErrorOutputOfEachRequest(): void
    {
        $this->createTestFile('first', '<?php file_put_contents("php://stderr", "first"); header("Location: /second.php");');
        $this->createTestFile('second', '<?php file_put_contents("php://stderr", "second");');
        $response = (new CliClient(new Client($this->testDocumentRoot)))->request('GET', 'http://localhost/first.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame("* first\n* second\n", $response->getInfo('debug'));
    }

    public function testARedirectToAStaticFile(): void
    {
        file_put_contents($this->testDocumentRoot . '/app.css', 'body{}');
        $client = new CliClient(new Client($this->testDocumentRoot, staticFiles: new StaticFiles()));

        $this->assertSame('body{}', $client->request('GET', 'http://localhost/?to=/app.css')->getContent());
    }

    /**
     * @param list<string> $locations Values of the Location headers the script sends
     * @param array<string, mixed> $options
     */
    private function requestRedirect(array $locations, int $status, string $url = 'http://localhost/', array $options = []): ResponseInterface
    {
        $this->createTestFile('index', sprintf(
            '<?php foreach (%s as $location) { header("Location: " . $location, false); } http_response_code(%d);',
            var_export($locations, true),
            $status
        ));

        return $this->createClient()->request('GET', $url, [
            'max_redirects' => 0,
        ] + $options);
    }

    private function createClient(): CliClient
    {
        return new CliClient(new Client($this->testDocumentRoot));
    }
}
