<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\Symfony;

use GuzzleHttp\Psr7\HttpFactory;
use n5s\HttpCli\Bridge\Symfony\CliClient;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\StreamableInterface;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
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
        $this->createTestFile('login', '<?php setcookie("user", "john doe", 0, "/"); setcookie("theme", "dark"); session_name("app"); session_id("chosen"); session_start(["use_strict_mode" => false, "cookie_httponly" => true, "cookie_samesite" => "Lax"]);');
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

    /**
     * Each line starts as the ones that cURL adds to the exchange: the profiler of Symfony takes any other for a header.
     */
    public function testTheErrorOutputIsInTheDebugInfo(): void
    {
        $this->createTestFile('index', '<?php file_put_contents("php://stderr", "first\nsecond\n"); echo "OK";');
        $response = $this->createClient()->request('GET', 'http://localhost/');

        $this->assertSame('OK', $response->getContent());
        $this->assertSame("* first\n* second\n", $response->getInfo('debug'));
        $this->assertSame("* first\n* second\n", $response->getInfo()['debug']);
    }

    public function testWithoutAnErrorOutputTheDebugInfoIsEmpty(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $response = $this->createClient()->request('GET', 'http://localhost/');

        $this->assertSame('OK', $response->getContent());
        $this->assertSame('', $response->getInfo('debug'));
    }

    public function testTheMessageOfAFatalErrorIsInTheDebugInfo(): void
    {
        $this->createTestFile('index', '<?php unknown_function();');
        $response = $this->createClient()->request('GET', 'http://localhost/');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^\* .*Call to undefined function unknown_function\(\)/', $response->getInfo('debug'));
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

    /**
     * As with a server that can't be reached
     */
    public function testAnErrorOfTheClientComesWithTheResponse(): void
    {
        $client = new CliClient(new Client($this->testDocumentRoot . '/missing'));
        $response = $client->request('GET', 'http://localhost/');

        try {
            $response->getStatusCode();
            $this->fail('Expected a TransportExceptionInterface');
        } catch (TransportExceptionInterface $e) {
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            $this->assertNotSame('', $e->getMessage());
            $this->assertSame($e->getMessage(), $response->getInfo('error'));
        }
    }

    public function testAPathThatNamesNothingIsMissing(): void
    {
        $client = new CliClient(new Client($this->testDocumentRoot, null));

        $this->assertSame(404, $client->request('GET', 'http://localhost/')->getStatusCode());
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
     * @param array<string, mixed> $options
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideBodies')]
    public function testTheBodyIsSentAsWithTheClientsOfSymfony(string $method, array $options, array $expected): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            echo json_encode([
                'type' => $_SERVER['CONTENT_TYPE'] ?? null,
                'post' => $_POST,
                'files' => array_map(static fn (array $file): array => [$file['name'], $file['type'], file_get_contents($file['tmp_name'])], $_FILES),
                'input' => file_get_contents('php://input'),
            ]);
            PHP);

        $response = $this->createClient()->request($method, 'http://localhost/', $options);

        $this->assertSame([
            'type' => null,
            'post' => [],
            'files' => [],
            'input' => '',
            ...$expected,
        ], $response->toArray());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function provideBodies(): iterable
    {
        $form = [
            'type' => 'application/x-www-form-urlencoded',
            'post' => [
                'a' => '1',
            ],
            'input' => 'a=1',
        ];
        /** @var resource $stream */
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'read,a=1');
        fseek($stream, 5);
        $parts = ['a', '=1', ''];

        yield 'resource, from its position' => ['POST', [
            'body' => $stream,
        ], $form];
        yield 'closure' => ['POST', [
            'body' => static function (int $size) use (&$parts): string {
                return array_shift($parts) ?? throw new \LogicException('The body was read again.');
            },
        ], $form];
        yield 'generator' => ['POST', [
            'body' => (static function (): \Generator {
                yield 'a';
                yield '';
                yield '=1';
            })(),
        ], $form];
        yield 'iterator' => ['POST', [
            'body' => new \ArrayIterator(['a=', '1']),
        ], $form];
        yield 'POST without a body' => ['POST', [], [
            'type' => 'application/x-www-form-urlencoded',
        ]];
        yield 'PUT without a body' => ['PUT', [], []];
        yield 'GET with a body' => ['GET', [
            'body' => 'a=1',
        ], [
            'type' => 'application/x-www-form-urlencoded',
            'input' => 'a=1',
        ]];
        yield 'empty objects and lists in JSON' => ['POST', [
            'json' => [
                'object' => new \stdClass(),
                'list' => [],
            ],
        ], [
            'type' => 'application/json',
            'input' => '{"object":{},"list":[]}',
        ]];
        /** @var resource $file */
        $file = fopen('data://text/plain,contents', 'r');
        stream_context_set_option($file, 'http', 'filename', 'a.txt');
        stream_context_set_option($file, 'http', 'content_type', 'text/x-test');

        yield 'file in a form' => ['POST', [
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=boundary',
            ],
            'body' => [
                'a' => '1',
                'file' => $file,
            ],
        ], [
            'type' => 'multipart/form-data; boundary=boundary',
            'post' => [
                'a' => '1',
            ],
            'files' => [
                'file' => ['a.txt', 'text/x-test', 'contents'],
            ],
        ]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideInvalidOptions')]
    public function testInvalidOptionsAreRefusedAtOnce(array $options, string $message): void
    {
        $client = $this->createClient();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $client->request('GET', 'http://localhost/', $options);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidOptions(): iterable
    {
        yield 'unknown option' => [[
            'form_params' => [],
        ], 'Unsupported option "form_params"'];
        yield 'NTLM' => [[
            'auth_ntlm' => 'user:password',
        ], 'Option "auth_ntlm" is not supported'];
        yield 'name of a header' => [[
            'headers' => [
                'X Name' => 'x',
            ],
        ], 'Invalid header name "X Name".'];
    }

    public function testInvalidDefaultOptionsAreRefusedAtOnce(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CliClient(new Client($this->testDocumentRoot), [
            'nope' => 1,
        ]);
    }

    public function testABodyThatIsNotAStringIsRefused(): void
    {
        $client = $this->createClient();

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('Return value of the "body" option callback must be string, "int" returned.');

        $client->request('POST', 'http://localhost/', [
            'body' => static fn (): int => 1,
        ]);
    }

    public function testOptionsOfANetworkAreIgnoredAndNullIsTheDefaultValue(): void
    {
        $this->createTestFile('index', '<?php if (isset($_GET["to"])) { header("Location: /"); } echo "body";');

        $response = $this->createClient()->request('GET', 'http://localhost/?to', [
            'max_redirects' => null,
            'timeout' => null,
            'body' => null,
            'auth_ntlm' => null,
            'proxy' => 'http://127.0.0.1:1',
            'verify_peer' => false,
            'bindto' => '127.0.0.1:0',
            'extra' => [
                'anything' => true,
            ],
        ]);

        $this->assertSame('body', $response->getContent());
    }

    public function testTheHeadersThatTheClientsOfSymfonyAdd(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["HTTP_ACCEPT"] ?? null, $_SERVER["HTTP_USER_AGENT"] ?? null, $_SERVER["HTTP_ACCEPT_ENCODING"] ?? null, $_SERVER["HTTP_ACCEPT_LANGUAGE"] ?? null]);');
        $client = $this->createClient();

        $this->assertSame(
            ['*/*', 'Symfony HttpClient (CLI)', extension_loaded('zlib') ? 'gzip' : null, null],
            $client->request('GET', 'http://localhost/')->toArray()
        );
        $this->assertSame(['text/html', 'test', 'identity', null], $client->request('GET', 'http://localhost/', [
            'headers' => [
                'Accept' => 'text/html',
                'User-Agent' => 'test',
                'Accept-Encoding' => 'identity',
            ],
        ])->toArray());
    }

    public function testTheLinesOfAHeaderThatRepeatsAreSent(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["HTTP_X_NAME"], $_SERVER["HTTP_X_EMPTY"]]);');

        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'headers' => [
                'X-Name' => ['one', 'two'],
                'X-Empty' => '',
            ],
        ]);

        $this->assertSame(['one, two', ''], $response->toArray());
    }

    public function testTheUserOfTheUrlIsSent(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["PHP_AUTH_USER"], $_SERVER["PHP_AUTH_PW"]]);');

        $response = $this->createClient()->request('GET', 'http://us%40er:pa%3Ass@localhost/');

        $this->assertSame(['us@er', 'pa:ss'], $response->toArray());
        $this->assertSame('http://localhost/', $response->getInfo('url'));
    }

    /**
     * @param array<string, string> $headers
     */
    #[RequiresPhpExtension('zlib')]
    #[TestWith([[], 'body'])]
    #[TestWith([[
        'Accept-Encoding' => 'gzip',
    ], null])]
    public function testACompressedBodyIsDecodedUnlessTheCallerAsksForIt(array $headers, ?string $expected): void
    {
        $this->createTestFile('index', '<?php header("Content-Encoding: gzip"); echo gzencode("body");');

        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'headers' => $headers,
        ]);

        $this->assertSame($expected ?? gzencode('body'), $response->getContent());
        $this->assertSame(['gzip'], $response->getHeaders()['content-encoding']);
    }

    /**
     * As the clients of Symfony, which only ask for gzip.
     */
    #[RequiresPhpExtension('zlib')]
    public function testADeflatedBodyIsLeftAsItIs(): void
    {
        $this->createTestFile('index', '<?php header("Content-Encoding: deflate"); echo gzcompress("body");');

        $this->assertSame(gzcompress('body'), $this->createClient()->request('GET', 'http://localhost/')->getContent());
    }

    public function testAHeaderValueWithAColonIsSent(): void
    {
        $this->createTestFile('index', '<?php echo $_SERVER["HTTP_REFERER"];');

        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'headers' => [
                'Referer' => 'http://example.com:8080/a',
            ],
        ]);

        $this->assertSame('http://example.com:8080/a', $response->getContent());
    }

    public function testAnInfiniteMaxDurationIsNoLimit(): void
    {
        $this->createTestFile('index', '<?php echo "body";');

        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'max_duration' => INF,
        ]);

        $this->assertSame('body', $response->getContent());
    }

    #[RequiresPhpExtension('zlib')]
    public function testABodyThatCanNotBeDecodedIsAnError(): void
    {
        $this->createTestFile('index', '<?php header("Content-Encoding: gzip"); echo "body";');
        $response = $this->createClient()
            ->request('GET', 'http://localhost/');

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('Error while processing content unencoding for "http://localhost/".');

        $response->getContent();
    }

    public function testHeadHasNoBody(): void
    {
        $this->createTestFile('index', '<?php header("Content-Length: 4"); echo "body";');

        $response = $this->createClient()->request('HEAD', 'http://localhost/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertSame(['4'], $response->getHeaders()['content-length']);
    }

    public function testInfoBeforeAndAfterTheResponse(): void
    {
        $this->createTestFile('index', '<?php header("X-Name: value"); usleep(50000);');
        $time = microtime(true);
        $response = $this->createClient()->request('POST', 'http://localhost/?a=1');
        $info = $response->getInfo();

        $this->assertSame(['POST', 0, 'http://localhost/?a=1', null, false, []], [
            $info['http_method'], $info['http_code'], $info['url'], $info['error'], $info['canceled'], $info['response_headers'],
        ]);
        $this->assertEqualsWithDelta($time, $info['start_time'], 5.0);

        $response->getHeaders();
        $info = $response->getInfo();

        $this->assertSame(['POST', 200, 'http://localhost/?a=1', null, false, 0, null], [
            $info['http_method'], $info['http_code'], $info['url'], $info['error'], $info['canceled'], $info['redirect_count'], $info['redirect_url'],
        ]);
        $this->assertSame('HTTP/1.1 200 OK', $info['response_headers'][0]);
        $this->assertContains('X-Name: value', $info['response_headers']);
        $this->assertGreaterThan(0.05, $info['total_time']);
    }

    public function testToArrayThrowsAfterACallThatDidNot(): void
    {
        $this->createTestFile('index', '<?php http_response_code(500); echo "[1]";');
        $response = $this->createClient()
            ->request('GET', 'http://localhost/');

        $this->assertSame([1], $response->toArray(false));

        $this->expectException(ServerException::class);

        $response->toArray();
    }

    public function testBufferOption(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        /** @var resource $stream */
        $stream = fopen('php://temp', 'w+');
        $client->request('GET', 'http://localhost/', [
            'buffer' => $stream,
        ])->getContent();

        $this->assertSame('body', stream_get_contents($stream, offset: 0));

        $response = $client->request('GET', 'http://localhost/', [
            'buffer' => false,
        ]);
        $this->assertSame('body', $response->getContent());

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('buffering is disabled');

        $response->getContent();
    }

    public function testOnProgressIsCalledWhenTheResponseIsRead(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $calls = [];
        $response = $this->createClient()
            ->request('GET', 'http://localhost/', [
                'on_progress' => static function (int $downloaded, int $size, array $info) use (&$calls): void {
                    $calls[] = [$downloaded, $size, $info['http_code']];
                },
            ]);

        $this->assertSame([], $calls);

        $response->getContent();

        $this->assertSame([[0, 0, 200], [4, 0, 200]], $calls);
    }

    public function testAnExceptionOfOnProgressComesWithTheResponse(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $exception = new \DomainException('stop');
        $response = $this->createClient()
            ->request('GET', 'http://localhost/', [
                'on_progress' => static fn () => throw $exception,
            ]);

        try {
            $response->getContent();
            $this->fail('Expected a TransportExceptionInterface');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame('stop', $e->getMessage());
            $this->assertSame($exception, $e->getPrevious());
        }
    }

    public function testTraceableHttpClientRecordsTheInfo(): void
    {
        $this->createTestFile('index', '<?php http_response_code(201); echo "body";');
        $client = new TraceableHttpClient($this->createClient());

        $this->assertSame('body', $client->request('GET', 'http://localhost/')->getContent());
        $this->assertSame(201, $client->getTracedRequests()[0]['info']['http_code']);
    }

    public function testScopingHttpClientAddsItsOptions(): void
    {
        $this->createTestFile('index', '<?php echo $_SERVER["REQUEST_URI"], " ", $_SERVER["HTTP_AUTHORIZATION"];');
        $client = ScopingHttpClient::forBaseUri($this->createClient(), 'http://localhost/api/', [
            'auth_bearer' => 'token',
        ]);

        $this->assertSame('/api/users?a=1 Bearer token', $client->request('GET', 'users', [
            'query' => [
                'a' => 1,
            ],
        ])->getContent());
    }

    public function testWithOptionsKeepsTheOtherDefaultOptions(): void
    {
        $this->createTestFile('index', '<?php echo $_SERVER["HTTP_HOST"], $_SERVER["REQUEST_URI"], " ", $_SERVER["HTTP_X_NAME"];');
        $client = new CliClient(new Client($this->testDocumentRoot), [
            'base_uri' => 'http://example.com/a/',
            'headers' => [
                'X-Name' => 'one',
            ],
        ]);
        $other = $client->withOptions([
            'headers' => [
                'X-Name' => 'two',
            ],
        ]);

        $this->assertSame('example.com/a/b one', $client->request('GET', 'b')->getContent());
        $this->assertSame('example.com/a/b two', $other->request('GET', 'b')->getContent());
    }

    private function createClient(string $file = 'index.php'): CliClient
    {
        return new CliClient(new Client($this->testDocumentRoot, $file));
    }
}
