<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\Guzzle;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;
use n5s\HttpCli\Bridge\Guzzle\CliHandler;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Goes through a real GuzzleHttp\Client, which merges its own configuration
 * (handler, base_uri, protocols, factories, redirect bookkeeping) into the
 * options the handler receives.
 */
final class GuzzleClientIntegrationTest extends AbstractHttpCliTestCase
{
    private const string REQUEST_SCRIPT = <<<'PHP'
        <?php
        $headers = array_filter($_SERVER, static fn (string $name): bool => preg_match('/^(CONTENT_|PHP_AUTH_|HTTP_(?!HOST$|USER_AGENT$|CONTENT_))/', $name) === 1, ARRAY_FILTER_USE_KEY);
        ksort($headers);
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'query' => $_SERVER['QUERY_STRING'] ?? '',
            'get' => $_GET,
            'post' => $_POST,
            'cookies' => $_COOKIE,
            'files' => array_map(static fn (array $file): array => array_diff_key($file, ['tmp_name' => 1, 'full_path' => 1]), $_FILES),
            'input' => file_get_contents('php://input'),
            'headers' => $headers,
        ]);
        PHP;

    private GuzzleClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestFile('index', '<?php
            $path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
            switch ($path) {
                case "/redirect":
                    http_response_code(302);
                    header("Location: /target");
                    break;
                case "/target":
                    echo "target reached";
                    break;
                case "/json":
                    header("Content-Type: application/json");
                    echo json_encode([
                        "method" => $_SERVER["REQUEST_METHOD"],
                        "body" => json_decode(file_get_contents("php://input"), true),
                    ]);
                    break;
                case "/missing":
                    http_response_code(404);
                    echo "not found";
                    break;
                case "/late-error":
                    ob_start(); // PHP has no buffer without a php.ini, and would send the status with the first output
                    register_shutdown_function(function (): void {
                        header("X-Late: yes");
                        eval("break;");
                    });
                    echo "body";
                    break;
                default:
                    echo "path " . $path;
            }
        ');

        $this->client = new GuzzleClient([
            'handler' => HandlerStack::create(new CliHandler(new Client($this->testDocumentRoot))),
            'base_uri' => 'http://localhost/',
        ]);
    }

    public function testGetRequest(): void
    {
        $response = $this->client->get('/hello');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('path /hello', (string) $response->getBody());
    }

    public function testFatalErrorInAShutdownFunctionThrowsAServerException(): void
    {
        try {
            $this->client->get('/late-error');
            $this->fail('The 500 response did not throw');
        } catch (ServerException $e) {
            $this->assertSame(500, $e->getResponse()->getStatusCode());
            $this->assertSame('yes', $e->getResponse()->getHeaderLine('X-Late'));
            $this->assertStringStartsWith('body', (string) $e->getResponse()->getBody());
        }
    }

    public function testPostJsonRequest(): void
    {
        $response = $this->client->post('/json', [
            RequestOptions::JSON => [
                'name' => 'John',
            ],
        ]);

        $this->assertSame([
            'method' => 'POST',
            'body' => [
                'name' => 'John',
            ],
        ], json_decode((string) $response->getBody(), true));
    }

    public function testRedirectIsFollowed(): void
    {
        $response = $this->client->get('/redirect');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('target reached', (string) $response->getBody());
    }

    public function testHttpErrorsThrowClientException(): void
    {
        $this->expectException(ClientException::class);

        $this->client->get('/missing');
    }

    public function testHttpErrorsDisabledReturnsResponse(): void
    {
        $response = $this->client->get('/missing', [
            RequestOptions::HTTP_ERRORS => false,
        ]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not found', (string) $response->getBody());
    }

    public function testStaticFileIsServed(): void
    {
        file_put_contents($this->testDocumentRoot . '/app.css', 'body{}');

        $client = new GuzzleClient([
            'handler' => HandlerStack::create(new CliHandler(new Client($this->testDocumentRoot, staticFiles: new StaticFiles()))),
            'base_uri' => 'http://localhost/',
        ]);

        $response = $client->get('/app.css?v=1');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/css; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('6', $response->getHeaderLine('Content-Length'));
        $this->assertSame('body{}', (string) $response->getBody());

        $response = $client->head('/app.css');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('6', $response->getHeaderLine('Content-Length'));
        $this->assertSame('', (string) $response->getBody());
    }

    public function testStaticFileIsWrittenToTheSink(): void
    {
        $bytes = random_bytes(2048);
        file_put_contents($this->testDocumentRoot . '/logo.png', $bytes);

        $client = new GuzzleClient([
            'handler' => HandlerStack::create(new CliHandler(new Client($this->testDocumentRoot, staticFiles: new StaticFiles()))),
            'base_uri' => 'http://localhost/',
        ]);

        $client->get('/logo.png', [
            RequestOptions::SINK => $this->tempDir . '/downloaded.png',
        ]);

        $this->assertSame($bytes, file_get_contents($this->tempDir . '/downloaded.png'));
    }

    public function testCookiesOfTheScriptReachTheCookieJar(): void
    {
        $this->createTestFile('login', '<?php setcookie("user", "john", time() + 3600, "/"); setcookie("theme", "dark", 0, "/"); session_name("app"); session_id("chosen"); session_start(["use_strict_mode" => false]);');
        $this->createTestFile('logout', '<?php setcookie("user", "", 0, "/");');
        $jar = new CookieJar();
        $options = [
            RequestOptions::COOKIES => $jar,
        ];

        $this->client->get('/login.php', $options);

        $this->assertSame([
            'user' => 'john',
            'theme' => 'dark',
            'app' => 'chosen',
        ], array_column($jar->toArray(), 'Value', 'Name'));
        $this->assertGreaterThan(time(), $jar->getCookieByName('user')?->getExpires());

        $this->client->get('/logout.php', $options);

        $this->assertSame(['theme', 'app'], array_column($jar->toArray(), 'Name'));
    }

    public function testRequestTriggersNoError(): void
    {
        $errors = [];
        set_error_handler(static function (int $severity, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $response = $this->client->get('/hello', [
                RequestOptions::TIMEOUT => 10,
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('path /hello', (string) $response->getBody());
        $this->assertSame([], $errors);
    }

    /**
     * What PHP gives to a script for the same call over HTTP.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideRequests')]
    public function testTheScriptGetsTheRequest(string $method, string $uri, array $options, array $expected): void
    {
        $this->createTestFile('request', self::REQUEST_SCRIPT);

        $response = $this->client->request($method, $uri, $options);
        $actual = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'method' => $method,
            'query' => '',
            'get' => [],
            'post' => [],
            'cookies' => [],
            'files' => [],
            'input' => '',
            'headers' => [],
            ...$expected,
        ], $actual);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, array<string, mixed>}>
     */
    public static function provideRequests(): iterable
    {
        yield 'no option' => ['GET', '/request.php', [], []];
        yield 'empty JSON object' => ['POST', '/request.php', [
            RequestOptions::JSON => new \stdClass(),
        ], [
            'input' => '{}',
            'headers' => [
                'CONTENT_LENGTH' => '2',
                'CONTENT_TYPE' => 'application/json',
            ],
        ]];
        yield 'JSON' => ['POST', '/request.php', [
            RequestOptions::JSON => [
                'object' => new \stdClass(),
                'path' => '/é',
            ],
        ], [
            'input' => '{"object":{},"path":"\/\u00e9"}',
            'headers' => [
                'CONTENT_LENGTH' => '31',
                'CONTENT_TYPE' => 'application/json',
            ],
        ]];
        yield 'form' => ['POST', '/request.php', [
            RequestOptions::FORM_PARAMS => [
                'name' => 'John Doe',
                'tags' => ['a', 'b&c'],
            ],
        ], [
            'post' => [
                'name' => 'John Doe',
                'tags' => ['a', 'b&c'],
            ],
            'input' => 'name=John+Doe&tags%5B0%5D=a&tags%5B1%5D=b%26c',
            'headers' => [
                'CONTENT_LENGTH' => '45',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            ],
        ]];
        // PHP only parses the forms of the POST method
        yield 'form with PUT' => ['PUT', '/request.php', [
            RequestOptions::FORM_PARAMS => [
                'a' => '1',
            ],
        ], [
            'input' => 'a=1',
            'headers' => [
                'CONTENT_LENGTH' => '3',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            ],
        ]];
        yield 'headers in lowercase' => ['POST', '/request.php', [
            RequestOptions::HEADERS => [
                'content-type' => 'text/x-custom',
                'x-multi' => ['one', 'two'],
            ],
            RequestOptions::BODY => 'raw',
        ], [
            'input' => 'raw',
            'headers' => [
                'CONTENT_LENGTH' => '3',
                'CONTENT_TYPE' => 'text/x-custom',
                'HTTP_X_MULTI' => 'one, two',
            ],
        ]];
        // Guzzle sends no type for these bodies
        yield 'string' => ['POST', '/request.php', [
            RequestOptions::BODY => 'a=1',
        ], [
            'input' => 'a=1',
            'headers' => [
                'CONTENT_LENGTH' => '3',
            ],
        ]];
        yield 'empty body' => ['POST', '/request.php', [], [
            'headers' => [
                'CONTENT_LENGTH' => '0',
            ],
        ]];
        yield 'body of GET' => ['GET', '/request.php', [
            RequestOptions::BODY => 'a=1',
        ], [
            'input' => 'a=1',
            'headers' => [
                'CONTENT_LENGTH' => '3',
            ],
        ]];
        // Over HTTP, cURL sends it in parts: PHP has the same body, without a CONTENT_LENGTH
        yield 'generator' => ['POST', '/request.php', [
            RequestOptions::BODY => (static function (): iterable {
                yield 'part 1, ';
                yield 'part 2';
            })(),
        ], [
            'input' => 'part 1, part 2',
            'headers' => [
                'CONTENT_LENGTH' => '14',
            ],
        ]];
        yield 'query of the URL' => ['GET', '/request.php?z=1&a=2&a=3&b[]=1&b[]=%20&e=', [], [
            'query' => 'z=1&a=2&a=3&b%5B%5D=1&b%5B%5D=%20&e=',
            'get' => [
                'z' => '1',
                'a' => '3',
                'b' => ['1', ' '],
                'e' => '',
            ],
        ]];
        // Replaces the one of the URL
        yield 'query' => ['GET', '/request.php?x=1', [
            RequestOptions::QUERY => [
                'q' => 'a b',
                'n' => ['1', '2'],
            ],
        ], [
            'query' => 'q=a%20b&n%5B0%5D=1&n%5B1%5D=2',
            'get' => [
                'q' => 'a b',
                'n' => ['1', '2'],
            ],
        ]];
        yield 'cookie jar' => ['GET', '/request.php', [
            RequestOptions::COOKIES => new CookieJar(false, [
                [
                    'Name' => 'encoded',
                    'Value' => 'x%20y',
                    'Domain' => 'localhost',
                ],
                [
                    'Name' => 'other-domain',
                    'Value' => '1',
                    'Domain' => 'other.example',
                ],
                [
                    'Name' => 'other-path',
                    'Value' => '1',
                    'Domain' => 'localhost',
                    'Path' => '/admin',
                ],
                [
                    'Name' => 'expired',
                    'Value' => '1',
                    'Domain' => 'localhost',
                    'Expires' => 1,
                ],
                [
                    'Name' => 'secure',
                    'Value' => '1',
                    'Domain' => 'localhost',
                    'Secure' => true,
                ],
            ]),
        ], [
            'cookies' => [
                'encoded' => 'x y',
            ],
            'headers' => [
                'HTTP_COOKIE' => 'encoded=x%20y',
            ],
        ]];
        yield 'basic authentication' => ['GET', '/request.php', [
            RequestOptions::AUTH => ['user', 'pa:ss'],
        ], [
            'headers' => [
                'HTTP_AUTHORIZATION' => 'Basic dXNlcjpwYTpzcw==',
                'PHP_AUTH_PW' => 'pa:ss',
                'PHP_AUTH_USER' => 'user',
            ],
        ]];
        yield 'credentials of the URL' => ['GET', 'http://u%40x:p@localhost/request.php', [], [
            'headers' => [
                'HTTP_AUTHORIZATION' => 'Basic dUB4OnA=',
                'PHP_AUTH_PW' => 'p',
                'PHP_AUTH_USER' => 'u@x',
            ],
        ]];
        yield 'header rather than the credentials of the URL' => ['GET', 'http://u:p@localhost/request.php', [
            RequestOptions::HEADERS => [
                'authorization' => 'Bearer token',
            ],
        ], [
            'headers' => [
                'HTTP_AUTHORIZATION' => 'Bearer token',
            ],
        ]];
        yield 'options of a connection' => ['GET', '/request.php', [
            RequestOptions::VERIFY => false,
            RequestOptions::CONNECT_TIMEOUT => 0.001,
            RequestOptions::PROXY => 'http://127.0.0.1:1',
            RequestOptions::DEBUG => false,
            RequestOptions::FORCE_IP_RESOLVE => 'v6',
            RequestOptions::EXPECT => true,
            RequestOptions::VERSION => '1.0',
        ], []];
    }

    public function testMultipart(): void
    {
        $this->createTestFile('request', self::REQUEST_SCRIPT);

        $response = $this->client->post('/request.php', [
            RequestOptions::MULTIPART => [
                [
                    'name' => 'tags[]',
                    'contents' => 'a',
                ],
                [
                    'name' => 'tags[]',
                    'contents' => 'b',
                ],
                [
                    'name' => 'files[x]',
                    'contents' => 'contents',
                    'filename' => 'a.txt',
                    'headers' => [
                        'Content-Type' => 'text/x-test',
                    ],
                ],
            ],
        ]);
        $actual = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'tags' => ['a', 'b'],
        ], $actual['post']);
        $this->assertSame([
            'files' => [
                'name' => [
                    'x' => 'a.txt',
                ],
                'type' => [
                    'x' => 'text/x-test',
                ],
                'error' => [
                    'x' => UPLOAD_ERR_OK,
                ],
                'size' => [
                    'x' => 8,
                ],
            ],
        ], $actual['files']);
        // PHP keeps nothing of a form with files
        $this->assertSame('', $actual['input']);
    }

    public function testCookiesGoBackToTheScript(): void
    {
        $this->createTestFile('set', '<?php setcookie("user", "john|doe %41+", 0, "/"); setcookie("other", "path", 0, "/other/");');
        $this->createTestFile('get', '<?php echo json_encode([$_COOKIE, $_SERVER["HTTP_COOKIE"] ?? null]);');
        $jar = new CookieJar();
        $jar->setCookie(new SetCookie([
            'Name' => 'site',
            'Value' => 'other',
            'Domain' => 'other.example',
        ]));
        $options = [
            RequestOptions::COOKIES => $jar,
        ];

        // No cookie of the jar is for this request
        $this->assertSame('[[],null]', (string) $this->client->get('http://localhost/get.php', $options)->getBody());

        $this->client->get('http://localhost/set.php', $options);
        $response = $this->client->get('http://localhost/get.php', $options);

        $this->assertSame([
            [
                'user' => 'john|doe %41+',
            ],
            'user=john%7Cdoe%20%2541%2B',
        ], json_decode((string) $response->getBody(), true));
    }

    public function testCookieHeader(): void
    {
        $this->createTestFile('get', '<?php echo json_encode([$_COOKIE, $_SERVER["HTTP_COOKIE"] ?? null]);');

        $response = $this->client->get('http://localhost/get.php', [
            RequestOptions::HEADERS => [
                'cookie' => 'a=%2541; a=2',
            ],
        ]);

        $this->assertSame([
            [
                'a' => '%41',
            ],
            'a=%2541; a=2',
        ], json_decode((string) $response->getBody(), true));
    }
}
