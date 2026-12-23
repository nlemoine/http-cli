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
        $this->createTestFile('login', '<?php setcookie("user", "john", time() + 3600, "/"); setcookie("theme", "dark", 0, "/"); session_name("app"); session_id("chosen"); session_start();');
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
     * @return iterable<string, array{array<string, mixed>, array<mixed>}>
     */
    public static function rawBodyProvider(): iterable
    {
        yield 'form_params' => [[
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
            'files' => [],
        ]];
        yield 'body with the type of a form' => [[
            RequestOptions::HEADERS => [
                'content-type' => 'application/x-www-form-urlencoded; charset=UTF-8',
            ],
            RequestOptions::BODY => 'a=1&b=2',
        ], [
            'post' => [
                'a' => '1',
                'b' => '2',
            ],
            'input' => 'a=1&b=2',
            'files' => [],
        ]];
        // Guzzle sends no type for this body
        yield 'body without a type' => [[
            RequestOptions::BODY => 'a=1',
        ], [
            'post' => [],
            'input' => 'a=1',
            'files' => [],
        ]];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<mixed> $expected
     */
    #[DataProvider('rawBodyProvider')]
    public function testBodyOfAPostRequest(array $options, array $expected): void
    {
        $this->createTestFile('form', '<?php echo json_encode(["post" => $_POST, "input" => file_get_contents("php://input"), "files" => $_FILES]);');

        $response = $this->client->post('/form.php', $options);

        $this->assertSame($expected, json_decode((string) $response->getBody(), true));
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

    public function testBasicAuth(): void
    {
        $this->createTestFile('auth', '<?php echo json_encode([$_SERVER["PHP_AUTH_USER"] ?? null, $_SERVER["PHP_AUTH_PW"] ?? null]);');

        $response = $this->client->get('/auth.php', [
            RequestOptions::AUTH => ['user', 'pa:ss'],
        ]);

        $this->assertSame('["user","pa:ss"]', (string) $response->getBody());
    }
}
