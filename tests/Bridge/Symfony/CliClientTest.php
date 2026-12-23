<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\Symfony;

use GuzzleHttp\Psr7\HttpFactory;
use n5s\HttpCli\Bridge\Symfony\CliClient;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\StreamableInterface;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class CliClientTest extends AbstractHttpCliTestCase
{
    public function testImplementsHttpClientInterface(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $client = $this->createClient('index.php');

        $this->assertInstanceOf(HttpClientInterface::class, $client);
    }

    public function testRequestReturnsResponseInterface(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $client = $this->createClient('index.php');

        $response = $client->request('GET', 'http://localhost/');

        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    // Basic Request Tests
    public function testBasicGetRequest(): void
    {
        $this->createTestFile('index', '<?php echo "Hello World";');
        $client = $this->createClient('index.php');

        $response = $client->request('GET', 'http://localhost/');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('Hello World', $response->getContent());
    }

    public function testGetRequestWithQueryParams(): void
    {
        $this->createTestFile('query', '<?php echo json_encode($_GET);');
        $client = $this->createClient('query.php');

        $response = $client->request('GET', 'http://localhost/query.php?foo=bar&baz=qux');

        $body = $response->toArray();
        $this->assertEquals('bar', $body['foo']);
        $this->assertEquals('qux', $body['baz']);
    }

    public function testGetRequestWithQueryOption(): void
    {
        $this->createTestFile('query', '<?php echo json_encode($_GET);');
        $client = $this->createClient('query.php');

        $response = $client->request('GET', 'http://localhost/query.php', [
            'query' => [
                'search' => 'test',
                'page' => '1',
            ],
        ]);

        $body = $response->toArray();
        $this->assertEquals('test', $body['search']);
        $this->assertEquals('1', $body['page']);
    }

    public function testBasicPostRequest(): void
    {
        $this->createTestFile('post', '<?php echo json_encode($_POST);');
        $client = $this->createClient('post.php');

        $response = $client->request('POST', 'http://localhost/post.php', [
            'body' => http_build_query([
                'name' => 'John',
                'email' => 'john@example.com',
            ]),
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
        ]);

        $body = $response->toArray();
        $this->assertEquals('John', $body['name']);
        $this->assertEquals('john@example.com', $body['email']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function formBodyProvider(): iterable
    {
        yield 'array' => ['POST', [
            'body' => [
                'name' => 'John Doe',
                'tags' => ['a', 'b'],
            ],
        ], [
            'post' => [
                'name' => 'John Doe',
                'tags' => ['a', 'b'],
            ],
            'input' => 'name=John+Doe&tags%5B0%5D=a&tags%5B1%5D=b',
        ]];
        yield 'string with a type' => ['POST', [
            'headers' => [
                'content-type' => 'Application/X-WWW-Form-URLencoded; charset=UTF-8',
            ],
            'body' => 'a=1&b=2',
        ], [
            'post' => [
                'a' => '1',
                'b' => '2',
            ],
            'input' => 'a=1&b=2',
        ]];
        // The clients of Symfony send the type of a form
        yield 'string without a type' => ['POST', [
            'body' => 'a=1',
        ], [
            'post' => [
                'a' => '1',
            ],
            'input' => 'a=1',
        ]];
        yield 'string with another type' => ['POST', [
            'headers' => [
                'Content-Type' => 'text/plain',
            ],
            'body' => 'a=1',
        ], [
            'post' => [],
            'input' => 'a=1',
        ]];
        yield 'PUT' => ['PUT', [
            'body' => [
                'a' => '1',
            ],
        ], [
            'post' => [],
            'input' => 'a=1',
        ]];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $expected
     */
    #[DataProvider('formBodyProvider')]
    public function testFormBody(string $method, array $options, array $expected): void
    {
        $this->createTestFile('form', '<?php echo json_encode(["post" => $_POST, "input" => file_get_contents("php://input")]);');

        $response = $this->createClient('form.php')->request($method, 'http://localhost/form.php', $options);

        $this->assertSame($expected, $response->toArray());
    }

    public function testARequestWithoutABodyHasNoType(): void
    {
        $this->createTestFile('type', '<?php echo json_encode($_SERVER["CONTENT_TYPE"] ?? null);');

        $response = $this->createClient('type.php')->request('GET', 'http://localhost/type.php');

        $this->assertSame('null', $response->getContent());
    }

    public function testPostRequestWithJsonBody(): void
    {
        $this->createTestFile('json', '<?php
            header("Content-Type: application/json");
            $input = json_decode(file_get_contents("php://input"), true);
            echo json_encode($input);
        ');
        $client = $this->createClient('json.php');

        $response = $client->request('POST', 'http://localhost/json.php', [
            'json' => [
                'key' => 'value',
                'nested' => [
                    'a' => 1,
                ],
            ],
        ]);

        $body = $response->toArray();
        $this->assertEquals('value', $body['key']);
        $this->assertEquals([
            'a' => 1,
        ], $body['nested']);
    }

    // Headers Tests
    public function testRequestWithCustomHeaders(): void
    {
        $this->createTestFile('headers', '<?php echo json_encode([
            "x_custom_header" => $_SERVER["HTTP_X_CUSTOM_HEADER"] ?? null,
            "accept" => $_SERVER["HTTP_ACCEPT"] ?? null,
        ]);');
        $client = $this->createClient('headers.php');

        $response = $client->request('GET', 'http://localhost/headers.php', [
            'headers' => [
                'X-Custom-Header' => 'CustomValue',
                'Accept' => 'application/json',
            ],
        ]);

        $body = $response->toArray();
        $this->assertEquals('CustomValue', $body['x_custom_header']);
        $this->assertEquals('application/json', $body['accept']);
    }

    public function testHeaderNameMadeOfDigits(): void
    {
        $this->createTestFile('index', '<?php echo json_encode($_SERVER["HTTP_123"] ?? null);');

        // Not '123' => 'x': Symfony expects "Name: value" when the key is an integer, with all its clients
        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'headers' => ['123: x'],
        ]);

        $this->assertSame('x', json_decode($response->getContent(), true));
    }

    public function testResponseHeaders(): void
    {
        $this->createTestFile('response_headers', '<?php
            header("X-Custom-Header: CustomValue");
            header("Content-Type: application/json");
            echo "{}";
        ');
        $client = $this->createClient('response_headers.php');

        $response = $client->request('GET', 'http://localhost/response_headers.php');
        $headers = $response->getHeaders();

        $this->assertArrayHasKey('x-custom-header', $headers);
        $this->assertEquals(['CustomValue'], $headers['x-custom-header']);
    }

    // Authentication Tests
    public function testBasicAuthArray(): void
    {
        $this->createTestFile('auth', '<?php echo json_encode([
            "authorization" => $_SERVER["HTTP_AUTHORIZATION"] ?? null,
        ]);');
        $client = $this->createClient('auth.php');

        $response = $client->request('GET', 'http://localhost/auth.php', [
            'auth_basic' => ['username', 'password'],
        ]);

        $body = $response->toArray();
        $expected = 'Basic ' . base64_encode('username:password');
        $this->assertEquals($expected, $body['authorization']);
    }

    public function testBasicAuthString(): void
    {
        $this->createTestFile('auth', '<?php echo json_encode([
            "authorization" => $_SERVER["HTTP_AUTHORIZATION"] ?? null,
        ]);');
        $client = $this->createClient('auth.php');

        $response = $client->request('GET', 'http://localhost/auth.php', [
            'auth_basic' => 'user:pass',
        ]);

        $body = $response->toArray();
        $expected = 'Basic ' . base64_encode('user:pass');
        $this->assertEquals($expected, $body['authorization']);
    }

    public function testBearerAuth(): void
    {
        $this->createTestFile('auth', '<?php echo json_encode([
            "authorization" => $_SERVER["HTTP_AUTHORIZATION"] ?? null,
        ]);');
        $client = $this->createClient('auth.php');

        $response = $client->request('GET', 'http://localhost/auth.php', [
            'auth_bearer' => 'my-token-123',
        ]);

        $body = $response->toArray();
        $this->assertEquals('Bearer my-token-123', $body['authorization']);
    }

    public function testAuthBasicFillsTheVariablesOfPhp(): void
    {
        $this->createTestFile('auth', '<?php echo json_encode([$_SERVER["PHP_AUTH_USER"] ?? null, $_SERVER["PHP_AUTH_PW"] ?? null]);');

        $response = $this->createClient('auth.php')->request('GET', 'http://localhost/auth.php', [
            'auth_basic' => ['user', 'pa:ss'],
        ]);

        $this->assertSame('["user","pa:ss"]', $response->getContent());
    }

    // Cookies Tests
    public function testCookiesAreSent(): void
    {
        $this->createTestFile('cookies', '<?php echo json_encode($_COOKIE);');
        $client = $this->createClient('cookies.php');

        $response = $client->request('GET', 'http://localhost/cookies.php', [
            'headers' => [
                'Cookie' => 'session_id=abc123; user=john',
            ],
        ]);

        $body = $response->toArray();
        $this->assertEquals('abc123', $body['session_id']);
        $this->assertEquals('john', $body['user']);
    }

    public function testCookieHeaderIsReadLikePhpDoes(): void
    {
        $this->createTestFile('cookies', '<?php echo json_encode([$_COOKIE, $_SERVER["HTTP_COOKIE"] ?? null]);');

        $response = $this->createClient('cookies.php')->request('GET', 'http://localhost/cookies.php', [
            'headers' => [
                'cookie' => 'user=john%7Cdoe%2541; user=second; a.b[c]=1; flag',
            ],
        ]);

        $this->assertSame([
            [
                'user' => 'john|doe%41',
                'a_b' => [
                    'c' => '1',
                ],
                'flag' => '',
            ],
            'user=john%7Cdoe%2541; user=second; a.b[c]=1; flag',
        ], $response->toArray());
    }

    public function testCookiesOfTheScriptAreInTheHeaders(): void
    {
        $this->createTestFile('login', '<?php setcookie("user", "john doe", 0, "/"); setcookie("theme", "dark"); session_name("app"); session_id("chosen"); session_start(["cookie_httponly" => true, "cookie_samesite" => "Lax"]);');
        $client = $this->createClient('login.php');

        $response = $client->request('GET', 'http://localhost/login.php');

        $this->assertSame(
            ['user=john%20doe; path=/', 'theme=dark', 'app=chosen; path=/; HttpOnly; SameSite=Lax'],
            $response->getHeaders()['set-cookie']
        );
    }

    // Response Status Tests
    public function testResponseStatusCode404(): void
    {
        $this->createTestFile('notfound', '<?php
            http_response_code(404);
            echo "Not Found";
        ');
        $client = $this->createClient('notfound.php');

        $response = $client->request('GET', 'http://localhost/notfound.php');

        $this->assertEquals(404, $response->getStatusCode());
        $this->assertEquals('Not Found', $response->getContent(false));
    }

    public function testResponseStatusCode404Throws(): void
    {
        $this->createTestFile('notfound', '<?php
            http_response_code(404);
            echo "Not Found";
        ');
        $client = $this->createClient('notfound.php');

        $response = $client->request('GET', 'http://localhost/notfound.php');

        $this->expectException(ClientException::class);
        $response->getContent(true);
    }

    public function testResponseStatusCode500(): void
    {
        $this->createTestFile('error', '<?php
            http_response_code(500);
            echo "Internal Server Error";
        ');
        $client = $this->createClient('error.php');

        $response = $client->request('GET', 'http://localhost/error.php');

        $this->assertEquals(500, $response->getStatusCode());
    }

    public function testResponseStatusCode500Throws(): void
    {
        $this->createTestFile('error', '<?php
            http_response_code(500);
            echo "Error";
        ');
        $client = $this->createClient('error.php');

        $response = $client->request('GET', 'http://localhost/error.php');

        $this->expectException(ServerException::class);
        $response->getContent(true);
    }

    public function testRedirectStatusCode(): void
    {
        $this->createTestFile('redirect', '<?php
            http_response_code(302);
            header("Location: /target.php");
        ');
        $client = $this->createClient('redirect.php');

        $response = $client->request('GET', 'http://localhost/redirect.php');

        $this->assertEquals(302, $response->getStatusCode());
        $headers = $response->getHeaders(false);
        $this->assertArrayHasKey('location', $headers);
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
        yield 'characters to encode' => [["/caf\u{e9} \u{e0}"], 'http://localhost/caf%C3%A9%20%C3%A0'];
        yield 'path that PHP sees as empty' => [['0'], 'http://localhost/dir/0'];
        yield 'port of the request' => [['next'], 'http://localhost:8080/next', 'http://localhost:8080/page'];

        yield 'no location' => [[], null];
        yield 'empty location' => [[''], null];
        yield 'backslash' => [['\\\\other.test/'], null];
        yield 'scheme that is not HTTP' => [['mailto:me@other.test'], null];
        yield 'malformed URL' => [['http://'], null];

        // Symfony's clients keep the first one, and its curl client ignores the empty ones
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

        $this->assertSame('http://example.test/dir/page?a=1#top', $response->getInfo('redirect_url'));
    }

    public function testResponseWithoutContentTypeIsHtml(): void
    {
        $this->createTestFile('index', '<?php ini_set("default_mimetype", "text/html"); ?><a href="/next">next</a>');
        $client = $this->createClient();

        $response = $client->request('GET', 'http://localhost/');

        $this->assertStringStartsWith('text/html', $response->getHeaders()['content-type'][0]);
        $this->assertStringStartsWith('text/html', $response->getInfo('content_type'));
    }

    // User Data Tests
    public function testUserDataIsAvailableThroughGetInfo(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $client = $this->createClient('index.php');
        $userData = new \stdClass();

        $response = $client->request('GET', 'http://localhost/index.php', [
            'user_data' => $userData,
        ]);

        $this->assertSame($userData, $response->getInfo('user_data'));
        $this->assertSame($userData, $response->getInfo()['user_data']);
    }

    public function testUserDataFromDefaultOptionsIsAvailableThroughGetInfo(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $client = $this->createClient('index.php')->withOptions([
            'user_data' => 'default',
        ]);

        $response = $client->request('GET', 'http://localhost/index.php');

        $this->assertSame('default', $response->getInfo('user_data'));
    }

    // Timeout Tests
    public function testTimeoutOption(): void
    {
        $this->createTestFile('slow', '<?php sleep(5); echo "Done";');
        $client = $this->createClient('slow.php');

        $this->expectException(TransportExceptionInterface::class);

        $client->request('GET', 'http://localhost/slow.php', [
            'timeout' => 0.5,
        ]);
    }

    // toArray Tests
    public function testToArrayParsesJson(): void
    {
        $this->createTestFile('json', '<?php
            header("Content-Type: application/json");
            echo json_encode(["status" => "success", "data" => [1, 2, 3]]);
        ');
        $client = $this->createClient('json.php');

        $response = $client->request('GET', 'http://localhost/json.php');
        $data = $response->toArray();

        $this->assertEquals('success', $data['status']);
        $this->assertEquals([1, 2, 3], $data['data']);
    }

    // getInfo Tests
    public function testGetInfoReturnsData(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $client = $this->createClient('index.php');

        $response = $client->request('GET', 'http://localhost/index.php');
        $info = $response->getInfo();

        $this->assertIsArray($info);
        $this->assertArrayHasKey('http_code', $info);
        $this->assertEquals(200, $info['http_code']);
    }

    // withOptions Tests
    public function testWithOptionsReturnsNewInstance(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $client = $this->createClient('index.php');

        $newClient = $client->withOptions([
            'timeout' => 30,
        ]);

        $this->assertNotSame($client, $newClient);
        $this->assertInstanceOf(CliClient::class, $newClient);
    }

    // Factory Methods Tests
    public function testCreateFactory(): void
    {
        $this->createTestFile('index', '<?php echo "Factory Test";');

        $client = CliClient::create($this->testDocumentRoot);
        $response = $client->request('GET', 'http://localhost/');

        $this->assertEquals('Factory Test', $response->getContent());
    }

    public function testCreateFromClient(): void
    {
        $this->createTestFile('test', '<?php echo "From Client";');

        $httpCliClient = new Client($this->testDocumentRoot, 'test.php');
        $client = CliClient::createFromClient($httpCliClient);
        $response = $client->request('GET', 'http://localhost/test.php');

        $this->assertEquals('From Client', $response->getContent());
    }

    // Stream Tests
    public function testStreamSingleResponse(): void
    {
        $this->createTestFile('stream', '<?php echo "Stream content";');
        $client = $this->createClient('stream.php');

        $response = $client->request('GET', 'http://localhost/stream.php');
        $stream = $client->stream($response);

        $chunks = [];
        foreach ($stream as $r => $chunk) {
            $this->assertSame($response, $r);
            $chunks[] = $chunk->getContent();
        }

        $this->assertSame(['', 'Stream content', ''], $chunks);
    }

    public function testStreamMultipleResponses(): void
    {
        $this->createTestFile('stream1', '<?php echo "Stream 1";');
        $this->createTestFile('stream2', '<?php echo "Stream 2";');

        $client1 = $this->createClient('stream1.php');
        $client2 = $this->createClient('stream2.php');

        $response1 = $client1->request('GET', 'http://localhost/stream1.php');
        $response2 = $client2->request('GET', 'http://localhost/stream2.php');

        $stream = $client1->stream([$response1, $response2]);

        $contents = [];
        foreach ($stream as $chunk) {
            $contents[] = $chunk->getContent();
        }

        $this->assertSame(['', 'Stream 1', '', '', 'Stream 2', ''], $contents);
    }

    /**
     * @param callable(ResponseInterface, ResponseInterface): iterable<ResponseInterface> $collect
     */
    #[DataProvider('streamKeysProvider')]
    public function testStreamYieldsEveryResponseWhateverTheKeys(callable $collect): void
    {
        $this->createTestFile('index', '<?php echo $_GET["n"];');
        $client = $this->createClient();

        $first = $client->request('GET', 'http://localhost/index.php?n=1');
        $second = $client->request('GET', 'http://localhost/index.php?n=2');

        $responses = [];
        $contents = [];
        foreach ($client->stream($collect($first, $second)) as $response => $chunk) {
            if ($chunk->isLast()) {
                $responses[] = $response;
            } elseif (! $chunk->isFirst()) {
                $contents[] = $chunk->getContent();
            }
        }

        $this->assertSame(['1', '2'], $contents);
        $this->assertSame([$first, $second], $responses);
    }

    /**
     * @return iterable<string, array{callable(ResponseInterface, ResponseInterface): iterable<ResponseInterface>}>
     */
    public static function streamKeysProvider(): iterable
    {
        yield 'string keys' => [
            static fn (ResponseInterface $a, ResponseInterface $b): array => [
                'a' => $a,
                'b' => $b,
            ],
        ];
        yield 'list with holes' => [
            static fn (ResponseInterface $a, ResponseInterface $b): array => [
                3 => $a,
                7 => $b,
            ],
        ];
        yield 'iterator with string keys' => [
            static fn (ResponseInterface $a, ResponseInterface $b): \Iterator => new \ArrayIterator([
                'a' => $a,
                'b' => $b,
            ]),
        ];
        // "yield from" keeps the keys of each array, so both responses come with the key 0
        yield 'generator that repeats a key' => [
            static fn (ResponseInterface $a, ResponseInterface $b): \Generator => (static function () use ($a, $b): \Generator {
                yield from [$a];
                yield from [$b];
            })(),
        ];
    }

    public function testStreamYieldsAFirstChunkTheContentThenALastChunk(): void
    {
        $client = $this->createClient();
        $this->createTestFile('index', '<?php echo "body";');

        $chunks = [];
        foreach ($client->stream($client->request('GET', 'http://localhost/')) as $chunk) {
            $chunks[] = [$chunk->isFirst(), $chunk->isLast(), $chunk->getOffset(), $chunk->getContent()];

            $this->assertFalse($chunk->isTimeout());
            $this->assertNull($chunk->getError());
            $this->assertNull($chunk->getInformationalStatus());
        }

        $this->assertSame([
            [true, false, 0, ''],
            [false, false, 0, 'body'],
            [false, true, 4, ''],
        ], $chunks);
    }

    public function testStreamOfAnEmptyBodyHasNoContentChunk(): void
    {
        $this->createTestFile('index', '<?php');
        $client = $this->createClient();

        $this->assertSame(['first', 'last'], self::describeStream($client, $client->request('GET', 'http://localhost/')));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cancelProvider')]
    public function testNoChunkFollowsACancel(callable $shouldCancel, array $expected): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $canceled = $client->request('GET', 'http://localhost/');
        $other = $client->request('GET', 'http://localhost/');

        $chunks = self::describeStream(
            $client,
            [$canceled, $other],
            static function (ResponseInterface $response, ChunkInterface $chunk) use ($canceled, $shouldCancel): void {
                if ($response === $canceled && $shouldCancel($chunk)) {
                    $response->cancel();
                }
            }
        );

        // The other response is not affected
        $this->assertSame([...$expected, 'first', 'content: body', 'last'], $chunks);
    }

    /**
     * @return iterable<string, array{callable(ChunkInterface): bool, list<string>}>
     */
    public static function cancelProvider(): iterable
    {
        yield 'on the first chunk' => [
            static fn (ChunkInterface $chunk): bool => $chunk->isFirst(),
            ['first'],
        ];
        yield 'on the content' => [
            static fn (ChunkInterface $chunk): bool => $chunk->getContent() !== '',
            ['first', 'content: body'],
        ];
    }

    public function testAResponseCanceledBeforeTheStreamYieldsNothing(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');
        $response->cancel();

        $this->assertSame([], self::describeStream($client, $response));
    }

    /**
     * @param list<string> $left
     */
    #[DataProvider('abandonedStreamProvider')]
    public function testStreamResumesWhereThePreviousOneStopped(callable $shouldStop, array $left): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');

        foreach ($client->stream($response) as $chunk) {
            if ($shouldStop($chunk)) {
                break;
            }
        }

        $this->assertSame($left, self::describeStream($client, $response));
        $this->assertSame(['last'], self::describeStream($client, $response));
        $this->assertSame('body', $response->getContent());
    }

    /**
     * @return iterable<string, array{callable(ChunkInterface): bool, list<string>}>
     */
    public static function abandonedStreamProvider(): iterable
    {
        yield 'on the first chunk' => [
            static fn (ChunkInterface $chunk): bool => $chunk->isFirst(),
            ['content: body', 'last'],
        ];
        yield 'on the content' => [
            static fn (ChunkInterface $chunk): bool => $chunk->getContent() !== '',
            ['last'],
        ];
    }

    /**
     * @param callable(ResponseInterface): mixed $read
     */
    #[DataProvider('readTheBodyProvider')]
    public function testStreamDoesNotRepeatABodyAlreadyRead(callable $read): void
    {
        $this->createTestFile('index', '<?php echo "[1]";');
        $client = $this->createClient();

        $response = $client->request('GET', 'http://localhost/');
        $read($response);
        $this->assertSame(['last'], self::describeStream($client, $response));

        $response = $client->request('GET', 'http://localhost/');
        $this->assertSame(['first', 'last'], self::describeStream(
            $client,
            $response,
            static function (ResponseInterface $response, ChunkInterface $chunk) use ($read): void {
                if ($chunk->isFirst()) {
                    $read($response);
                }
            }
        ));
    }

    /**
     * @return iterable<string, array{callable(ResponseInterface): mixed}>
     */
    public static function readTheBodyProvider(): iterable
    {
        yield 'getContent()' => [
            static fn (ResponseInterface $response): string => $response->getContent(),
        ];
        yield 'toArray()' => [
            static fn (ResponseInterface $response): array => $response->toArray(),
        ];
    }

    public function testStreamYieldsAResponseGivenTwiceOnlyOnce(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');

        $this->assertSame(['first', 'content: body', 'last'], self::describeStream($client, [$response, $response]));
    }

    public function testStreamRefusesWhatIsNotAResponseOfTheClient(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('null given');

        self::describeStream($client, [$response, null, $response]);
    }

    public function testResponsesCanBeReadThroughASymfonyDecorator(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = new RetryableHttpClient($this->createClient());

        // The decorator reads the status from a first stream, then the content from a second one
        $response = $client->request('GET', 'http://localhost/');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('body', $response->getContent());

        $this->assertSame(
            ['first', 'content: body', 'last'],
            self::describeStream($client, $client->request('GET', 'http://localhost/'))
        );
    }

    /**
     * @param callable(HttpClientInterface): HttpClientInterface $decorate
     */
    #[DataProvider('streamableClientProvider')]
    public function testToStreamGivesTheWholeBodyEachTime(callable $decorate): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $decorate($this->createClient());
        $response = $client->request('GET', 'http://localhost/');

        $this->assertTrue(method_exists($response, 'toStream'));
        $this->assertSame('body', stream_get_contents($response->toStream()));
        $this->assertSame('body', stream_get_contents($response->toStream()));

        $response = $client->request('GET', 'http://localhost/');

        $this->assertSame(['first', 'content: body', 'last'], self::describeStream($client, $response));
        $this->assertTrue(method_exists($response, 'toStream'));
        $this->assertSame('body', stream_get_contents($response->toStream()));
    }

    /**
     * @return iterable<string, array{callable(HttpClientInterface): HttpClientInterface}>
     */
    public static function streamableClientProvider(): iterable
    {
        yield 'the client itself' => [
            static fn (HttpClientInterface $client): HttpClientInterface => $client,
        ];
        yield 'TraceableHttpClient' => [
            static fn (HttpClientInterface $client): HttpClientInterface => new TraceableHttpClient($client),
        ];
        yield 'RetryableHttpClient' => [
            static fn (HttpClientInterface $client): HttpClientInterface => new RetryableHttpClient($client),
        ];
    }

    public function testToStreamThrowsOnAnErrorUnlessAskedNotTo(): void
    {
        $this->createTestFile('index', '<?php http_response_code(404); echo "not found";');
        $response = $this->createClient()
            ->request('GET', 'http://localhost/');

        $this->assertInstanceOf(StreamableInterface::class, $response);
        $this->assertSame('not found', stream_get_contents($response->toStream(false)));

        $this->expectException(ClientException::class);

        $response->toStream();
    }

    public function testPsr18ClientReadsTheBody(): void
    {
        $this->createTestFile('index', '<?php http_response_code(404); echo "not found";');
        $factory = new HttpFactory();
        $client = new Psr18Client($this->createClient(), $factory, $factory);

        $response = $client->sendRequest($factory->createRequest('GET', 'http://localhost/'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not found', (string) $response->getBody());
    }

    public function testRetryableHttpClientRetries(): void
    {
        $this->createTestFile('index', '<?php
            $file = __DIR__ . "/attempts";
            file_put_contents($file, "x", FILE_APPEND);
            $attempts = filesize($file);
            http_response_code($attempts < 3 ? 503 : 200);
            echo "attempt ", $attempts;
        ');
        $client = new RetryableHttpClient($this->createClient(), new GenericRetryStrategy(delayMs: 0));

        $response = $client->request('GET', 'http://localhost/');

        $this->assertSame('attempt 3', $response->getContent());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testNoPrivateNetworkHttpClientFollowsARedirectToAnotherHostWithoutTheCredentials(): void
    {
        $this->createTestFile('index', '<?php
            $authorization = $_SERVER["HTTP_AUTHORIZATION"] ?? "none";
            if ($_SERVER["HTTP_HOST"] === "93.184.216.34") {
                header("Location: http://93.184.216.35/?first=" . urlencode($authorization));
                exit;
            }
            echo $_SERVER["HTTP_HOST"], ", first: ", $_GET["first"], ", then: ", $authorization;
        ');
        // Public IP addresses, so that the decorator makes no DNS query
        $client = new NoPrivateNetworkHttpClient($this->createClient());

        $response = $client->request('GET', 'http://93.184.216.34/', [
            'headers' => [
                'Authorization' => 'Bearer secret',
            ],
        ]);

        $this->assertSame('93.184.216.35, first: Bearer secret, then: none', $response->getContent());
        $this->assertSame(1, $response->getInfo('redirect_count'));
    }

    public function testConstructorDefaultHeadersAreSent(): void
    {
        $this->createTestFile('headers', '<?php echo $_SERVER["HTTP_X_DEFAULT"] ?? "missing";');
        $client = new CliClient(new Client($this->testDocumentRoot, 'headers.php'), [
            'headers' => [
                'X-Default' => 'from-defaults',
            ],
        ]);

        $response = $client->request('GET', 'http://localhost/headers.php');

        $this->assertSame('from-defaults', $response->getContent());
    }

    public function testGetInfoUrlIsTheRequestedUrl(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $client = $this->createClient('index.php');

        $response = $client->request('GET', 'http://localhost/index.php?a=1');

        $this->assertSame('http://localhost/index.php?a=1', $response->getInfo('url'));
    }

    public function testTransportExceptionKeepsMessageAndPrevious(): void
    {
        $client = new CliClient(new Client($this->testDocumentRoot, null));

        try {
            $client->request('GET', 'http://localhost/');
            $this->fail('Expected a TransportExceptionInterface');
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString('No file to execute', $e->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            $this->assertSame($e->getMessage(), $e->getPrevious()->getMessage());
        }
    }

    public function testStaticFileIsServed(): void
    {
        $this->createTestFile('index', '<?php echo "front controller";');
        file_put_contents($this->testDocumentRoot . '/app.css', 'body{}');

        $client = new CliClient(new Client($this->testDocumentRoot, staticFiles: new StaticFiles()));

        $response = $client->request('GET', 'http://localhost/app.css');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['text/css; charset=UTF-8'], $response->getHeaders()['content-type']);
        $this->assertSame(['6'], $response->getHeaders()['content-length']);
        $this->assertSame('body{}', $response->getContent());
        $this->assertSame('front controller', $client->request('GET', 'http://localhost/missing.css')->getContent());

        $response = $client->request('HEAD', 'http://localhost/app.css');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['6'], $response->getHeaders()['content-length']);
        $this->assertSame('', $response->getContent());
    }

    /**
     * @param ResponseInterface|iterable<ResponseInterface> $responses
     * @param (callable(ResponseInterface, ChunkInterface): void)|null $onChunk
     * @return list<string>
     */
    private static function describeStream(HttpClientInterface $client, ResponseInterface|iterable $responses, ?callable $onChunk = null): array
    {
        $chunks = [];

        // The usual way to read a stream: each chunk matches one branch only
        foreach ($client->stream($responses) as $response => $chunk) {
            if ($chunk->isFirst()) {
                $chunks[] = 'first';
            } elseif ($chunk->isLast()) {
                $chunks[] = 'last';
            } else {
                $chunks[] = 'content: ' . $chunk->getContent();
            }

            if ($onChunk !== null) {
                $onChunk($response, $chunk);
            }
        }

        return $chunks;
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

        return $this->createClient()->request('GET', $url, $options);
    }

    private function createClient(string $file = 'index.php'): CliClient
    {
        return new CliClient(new Client($this->testDocumentRoot, $file));
    }
}
