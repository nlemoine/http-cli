<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\WordPress;

use LogicException;
use n5s\HttpCli\Bridge\WordPress\Cli;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use SplFileInfo;
use stdClass;
use WpOrg\Requests\Capability;
use WpOrg\Requests\Cookie;
use WpOrg\Requests\Cookie\Jar;
use WpOrg\Requests\Exception;
use WpOrg\Requests\Exception\InvalidArgument;
use WpOrg\Requests\Hooks;
use WpOrg\Requests\Proxy\Http;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response as RequestsResponse;
use WpOrg\Requests\Session;

/**
 * The expected values are the ones of the cURL transport of Requests with a real server, unless a comment says otherwise.
 */
class CliTest extends AbstractHttpCliTestCase
{
    /**
     * Prints the request. The host is left out, and so are the entries that depend on the version of PHP.
     */
    private const string PRINT_REQUEST = <<<'PHP'
        <?php
        $headers = array_filter($_SERVER, static fn (string $name): bool => str_starts_with($name, 'HTTP_') && $name !== 'HTTP_HOST', ARRAY_FILTER_USE_KEY);
        ksort($headers);
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'uri' => $_SERVER['REQUEST_URI'],
            'headers' => $headers,
            'type' => $_SERVER['CONTENT_TYPE'] ?? null,
            'get' => $_GET,
            'post' => $_POST,
            'cookie' => $_COOKIE,
            'input' => file_get_contents('php://input'),
            'user' => [$_SERVER['PHP_AUTH_USER'] ?? null, $_SERVER['PHP_AUTH_PW'] ?? null],
        ]);
        PHP;

    private const string FORM = 'application/x-www-form-urlencoded';

    private const array DEFAULT_HEADERS = [
        'HTTP_ACCEPT' => '*/*',
        'HTTP_ACCEPT_ENCODING' => 'deflate, gzip',
        'HTTP_CONNECTION' => 'close',
        'HTTP_USER_AGENT' => 'php-requests/' . Requests::VERSION,
    ];

    /**
     * @param array<string, string> $headers
     * @param string|array<mixed> $data
     * @param array<string, mixed> $options
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideRequests')]
    public function testTheScriptGetsTheRequest(string $type, string $url, array $headers, string|array $data, array $options, array $expected): void
    {
        $this->createTestFile('index', self::PRINT_REQUEST);

        $response = Requests::request($url, $headers, $data, $type, $options + $this->getOptions());

        $this->assertSame([
            'method' => $type,
            'uri' => '/',
            'headers' => self::DEFAULT_HEADERS,
            'type' => null,
            'get' => [],
            'post' => [],
            'cookie' => [],
            'input' => '',
            'user' => [null, null],
            ...$expected,
        ], json_decode($response->body, true));
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>, string|array<mixed>, array<string, mixed>, array<string, mixed>}>
     */
    public static function provideRequests(): iterable
    {
        yield 'GET' => ['GET', 'http://example.com/a%20b?c[]=d', [], [], [], [
            'uri' => '/a%20b?c%5B%5D=d',
            'get' => [
                'c' => ['d'],
            ],
        ]];
        yield 'GET with data' => ['GET', 'http://localhost/?x=1#fragment', [], [
            'q' => 'a b',
            'n' => ['1', '2'],
        ], [], [
            'uri' => '/?x=1&q=a+b&n%5B0%5D=1&n%5B1%5D=2',
            'get' => [
                'x' => '1',
                'q' => 'a b',
                'n' => ['1', '2'],
            ],
        ]];
        // The cURL transport adds the data after the fragment, and never sends it
        yield 'GET with data and a fragment' => ['GET', 'http://localhost/#fragment', [], [
            'a' => 'b',
        ], [], [
            'uri' => '/?a=b',
            'get' => [
                'a' => 'b',
            ],
        ]];
        // The real transports of Requests throw a TypeError
        yield 'GET with a string' => ['GET', 'http://localhost/', [], 'a=b', [], [
            'uri' => '/?a=b',
            'get' => [
                'a' => 'b',
            ],
        ]];
        yield 'DELETE with data' => ['DELETE', 'http://localhost/', [], [
            'a' => 'b',
        ], [], [
            'uri' => '/?a=b',
            'get' => [
                'a' => 'b',
            ],
        ]];
        // As WordPress does for every method but GET and HEAD
        yield 'DELETE with a body' => ['DELETE', 'http://localhost/', [], [
            'a' => 'b',
        ], [
            'data_format' => 'body',
        ], [
            'type' => self::FORM,
            'input' => 'a=b',
        ]];
        yield 'POST of an array' => ['POST', 'http://localhost/', [], [
            'a' => '1',
            'b' => [
                'x' => 'y z',
            ],
        ], [], [
            'type' => self::FORM,
            'post' => [
                'a' => '1',
                'b' => [
                    'x' => 'y z',
                ],
            ],
            'input' => 'a=1&b%5Bx%5D=y+z',
        ]];
        yield 'POST of a string' => ['POST', 'http://localhost/', [], 'a=1&b[x]=y%20z', [], [
            'type' => self::FORM,
            'post' => [
                'a' => '1',
                'b' => [
                    'x' => 'y z',
                ],
            ],
            'input' => 'a=1&b[x]=y%20z',
        ]];
        yield 'POST without data' => ['POST', 'http://localhost/', [], [], [], [
            'type' => self::FORM,
        ]];
        yield 'POST of a query' => ['POST', 'http://localhost/', [], [
            'a' => '1',
        ], [
            'data_format' => 'query',
        ], [
            'uri' => '/?a=1',
            'type' => self::FORM,
            'get' => [
                'a' => '1',
            ],
        ]];
        foreach (['content-type', 'Content-Type'] as $name) {
            yield 'POST of an array with another type, ' . $name => ['POST', 'http://localhost/', [
                $name => 'application/json',
            ], [
                'a' => '1',
            ], [], [
                'type' => 'application/json',
                'input' => 'a=1',
            ]];
        }
        yield 'PUT' => ['PUT', 'http://localhost/', [], 'raw', [], [
            'type' => self::FORM,
            'input' => 'raw',
        ]];
        yield 'PATCH without data' => ['PATCH', 'http://localhost/', [], [], [], []];
        yield 'headers' => ['GET', 'http://localhost/', [
            'accept' => 'text/x-test',
            'user-agent' => 'mine',
            'X-A' => 'b',
            '123' => 'digits',
        ], [], [
            'useragent' => 'option',
        ], [
            'headers' => [
                'HTTP_123' => 'digits',
                'HTTP_ACCEPT' => 'text/x-test',
                'HTTP_ACCEPT_ENCODING' => 'deflate, gzip',
                'HTTP_CONNECTION' => 'close',
                'HTTP_USER_AGENT' => 'mine',
                'HTTP_X_A' => 'b',
            ],
        ]];
        yield 'useragent' => ['GET', 'http://localhost/', [], [], [
            'useragent' => 'WordPress/7.0',
        ], [
            'headers' => self::sortHeaders([
                'HTTP_USER_AGENT' => 'WordPress/7.0',
            ]),
        ]];
        yield 'empty headers' => ['GET', 'http://localhost/', [
            'X-A' => '',
            'Accept' => '',
        ], [], [
            'useragent' => '',
        ], [
            'headers' => [
                'HTTP_ACCEPT_ENCODING' => 'deflate, gzip',
                'HTTP_CONNECTION' => 'close',
            ],
        ]];
        yield 'auth' => ['GET', 'http://localhost/', [], [], [
            'auth' => ['user', 'pa:ss'],
        ], self::expectUser('user', 'pa:ss')];
        yield 'user of the URL' => ['GET', 'http://us%65r:p%40ss@localhost/', [], [], [], self::expectUser('user', 'p@ss')];
        yield 'auth and user of the URL' => ['GET', 'http://url:pass@localhost/', [], [], [
            'auth' => ['user', 'pass'],
        ], self::expectUser('user', 'pass')];
        yield 'Authorization header' => ['GET', 'http://url:pass@localhost/', [
            'authorization' => 'Bearer token',
        ], [], [
            'auth' => ['user', 'pass'],
        ], [
            'headers' => self::sortHeaders([
                'HTTP_AUTHORIZATION' => 'Bearer token',
            ]),
        ]];
        yield 'cookies' => ['GET', 'http://localhost/', [], [], [
            'cookies' => [
                'a' => 'x%20y',
                'b' => '2',
            ],
        ], [
            'headers' => self::sortHeaders([
                'HTTP_COOKIE' => 'a=x%20y; b=2',
            ]),
            'cookie' => [
                'a' => 'x y',
                'b' => '2',
            ],
        ]];
        yield 'cookies of a jar' => ['GET', 'http://localhost/', [], [], [
            'cookies' => new Jar([
                'a' => new Cookie('a', 'b%7Cc'),
                'expired' => new Cookie('expired', 'd', [
                    'expires' => 1,
                ]),
                'other' => new Cookie('other', 'e', [
                    'domain' => 'example.com',
                ]),
            ]),
        ], [
            'headers' => self::sortHeaders([
                'HTTP_COOKIE' => 'a=b%7Cc',
            ]),
            'cookie' => [
                'a' => 'b|c',
            ],
        ]];
        yield 'user of the URL and an empty Authorization header' => ['GET', 'http://user:pass@localhost/', [
            'authorization' => '',
        ], [], [], []];
        yield 'auth and an empty Authorization header' => ['GET', 'http://localhost/', [
            'Authorization' => ' ',
        ], [], [
            'auth' => ['user', 'pass'],
        ], []];
        yield 'TRACE has no body' => ['TRACE', 'http://localhost/', [], [
            'a' => 'b',
        ], [], []];
        // No proxy receives the request, and a real one would not forward the password
        yield 'ignored options' => ['GET', 'http://localhost/', [], [], [
            'connect_timeout' => 0.001,
            'protocol_version' => 1.0,
            'proxy' => new Http(['127.0.0.1:9', 'user', 'pass']),
            'verify' => '/missing.pem',
            'verifyname' => true,
            'option_of_a_later_version' => true,
        ], []];
    }

    #[TestWith(['https://example.com/', 'on 443'])]
    #[TestWith(['HTTP://example.com:8080/', ' 8080'])]
    public function testTheSchemeOfTheUrl(string $url, string $expected): void
    {
        $this->createTestFile('index', '<?php echo $_SERVER["HTTPS"] ?? "", " ", $_SERVER["SERVER_PORT"];');

        $this->assertSame($expected, Requests::get($url, [], $this->getOptions())->body);
    }

    public function testACookieIsSentWithTheRequestThatFollowsARedirect(): void
    {
        $this->createTestFile('login', '<?php setcookie("user", $_POST["user"], 0, "/"); setcookie("gone", "", 1, "/"); header("Location: account");');
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["REQUEST_URI"], $_COOKIE]);');

        $response = Requests::post('http://localhost/login.php', [], [
            'user' => 'john|doe %41+',
        ], $this->getOptions());

        $this->assertSame('["\/account",{"user":"john|doe %41+"}]', $response->body);
        $this->assertSame(1, $response->redirects);
        $this->assertSame(302, $response->history[0]->status_code);
        $this->assertSame('http://localhost/account', $response->url);
    }

    public function testASessionOfRequestsKeepsTheSessionOfPhp(): void
    {
        $this->createTestFile('index', '<?php session_start(); echo $_SESSION["n"] = ($_SESSION["n"] ?? 0) + 1;');
        $session = new Session('http://localhost/', [], [], $this->getOptions());

        $this->assertSame('1', $session->get('')->body);
        $this->assertSame('2', $session->get('other')->body);
    }

    /**
     * Requests registers the authentication again for each redirect.
     */
    public function testTheAuthenticationIsSentOnceAfterARedirect(): void
    {
        $this->createTestFile('index', '<?php if (! isset($_GET["n"])) { header("Location: /?n=1"); } echo $_SERVER["HTTP_AUTHORIZATION"];');

        $response = Requests::get('http://localhost/', [], [
            'auth' => ['user', 'pass'],
        ] + $this->getOptions());

        $this->assertSame('Basic ' . base64_encode('user:pass'), $response->body);
    }

    public function testTooManyRedirects(): void
    {
        $this->createTestFile('index', '<?php header("Location: /");');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Too many redirects');

        Requests::get('http://localhost/', [], [
            'redirects' => 1,
        ] + $this->getOptions());
    }

    public function testTheResponse(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            header('HTTP/1.1 404 Nothing Here');
            header('Content-Type: text/plain;charset=UTF-8');
            header('X-A: 1');
            header('X-A: 2', false);
            setcookie('a', 'b');
            echo "HTTP/1.1 200 OK\r\nX-B: 1\r\n\r\nbody";
            PHP);
        $transport = $this->createTransport();

        $response = Requests::get('http://localhost/?a', [], [
            'transport' => $transport,
        ]);

        $this->assertSame(404, $response->status_code);
        $this->assertFalse($response->success);
        $this->assertStringStartsWith("HTTP/1.1 404 Nothing Here\r\n", $response->raw);
        $this->assertSame('1,2', $response->headers['X-A']);
        $this->assertFalse(isset($response->headers['X-B']));
        $this->assertSame('b', (string) $response->cookies['a']);
        $this->assertSame("HTTP/1.1 200 OK\r\nX-B: 1\r\n\r\nbody", $response->body);
        $this->assertSame($response->raw, $transport->headers);
        $this->assertGreaterThan(0.0, $transport->info['total_time']);
        $this->assertSame([
            'url' => 'http://localhost/?a',
            'http_code' => 404,
            'method' => 'GET',
            'content_length' => 31,
            'content_type' => 'text/plain;charset=UTF-8',
            'size_download' => 31,
            'redirect_count' => 0,
        ], array_diff_key($transport->info, [
            'total_time' => true,
        ]));
    }

    public function testACompressedResponse(): void
    {
        $this->createTestFile('index', '<?php ini_set("zlib.output_compression", "1"); echo str_repeat("hello ", 1000);');

        $response = Requests::get('http://localhost/', [], $this->getOptions());

        $this->assertSame('gzip', $response->headers['Content-Encoding']);
        $this->assertSame(str_repeat('hello ', 1000), $response->body);
    }

    /**
     * Requests decompresses neither a file nor the beginning of a body: the script must not compress them.
     */
    public function testAResponseThatRequestsCanNotDecompress(): void
    {
        $this->createTestFile('index', '<?php ini_set("zlib.output_compression", "1"); echo str_repeat("hello ", 1000);');
        $file = $this->tempDir . '/download';

        $response = Requests::get('http://localhost/', [], [
            'max_bytes' => 8,
        ] + $this->getOptions());
        Requests::get('http://localhost/', [], [
            'filename' => $file,
        ] + $this->getOptions());

        $this->assertSame('hello he', $response->body);
        $this->assertStringEqualsFile($file, str_repeat('hello ', 1000));
    }

    public function testAHeadRequestHasNoBody(): void
    {
        $this->createTestFile('index', '<?php header("X-A: 1"); echo "body";');

        $response = Requests::head('http://localhost/', [], $this->getOptions());

        $this->assertSame('1', $response->headers['X-A']);
        $this->assertSame('', $response->body);
    }

    public function testAHeadRequestSendsNoBody(): void
    {
        $this->createTestFile('index', '<?php header("X-Length: " . strlen(file_get_contents("php://input"))); header("X-Type: " . ($_SERVER["CONTENT_TYPE"] ?? "none"));');

        $response = Requests::request('http://localhost/', [], [
            'a' => 'b',
        ], 'HEAD', [
            'data_format' => 'body',
        ] + $this->getOptions());

        $this->assertSame(['0', 'none'], [$response->headers['X-Length'], $response->headers['X-Type']]);
    }

    public function testAResponseWithoutPhp(): void
    {
        file_put_contents($this->testDocumentRoot . '/app.css', 'body{}');
        $options = [
            'transport' => new Cli(new Client($this->testDocumentRoot, staticFiles: new StaticFiles(), server: new BuiltInServer('there-is-no-php-here'))),
        ];

        $response = Requests::get('http://localhost/app.css', [], $options);

        $this->assertSame([200, 'body{}'], [$response->status_code, $response->body]);
        $this->assertSame('text/css; charset=UTF-8', $response->headers['content-type']);
        $this->assertSame(404, Requests::get('http://localhost/missing.php', [], $options)->status_code);
    }

    public function testTheBodyGoesToTheFile(): void
    {
        $this->createTestFile('index', '<?php header("X-A: 1"); echo "a: b\r\n\r\n", str_repeat("c", 100000);');
        $file = $this->tempDir . '/download';
        file_put_contents($file, 'previous');
        $openFiles = null;
        $hooks = new Hooks();
        $hooks->register('cli.after_request', static function () use (&$openFiles): void {
            $openFiles = array_map(static fn ($stream): string => stream_get_meta_data($stream)['uri'] ?? '', get_resources('stream'));
        });

        $response = Requests::get('http://localhost/', [], [
            'filename' => $file,
            'hooks' => $hooks,
        ] + $this->getOptions());

        // Windows can neither move nor remove an open file
        $this->assertIsArray($openFiles);
        $this->assertNotContains($file, $openFiles);

        $this->assertStringEqualsFile($file, "a: b\r\n\r\n" . str_repeat('c', 100000));
        $this->assertSame('', $response->body);
        $this->assertSame('1', $response->headers['X-A']);
        $this->assertFalse(isset($response->headers['a']));
        $this->assertStringEndsNotWith("\n", $response->raw);
    }

    public function testTheBodyGoesToTheFileWhileItArrives(): void
    {
        $file = $this->tempDir . '/download';
        // It waits for the first part to be in the file
        $this->createTestFile('index', <<<'PHP'
            <?php
            echo str_repeat('a', 10000);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
            for ($i = 0; $i < 1000 && (int) @filesize(dirname(__DIR__) . '/download') < 10000; $i++) {
                usleep(10000);
                clearstatcache();
            }
            echo $i < 1000 ? 'end' : 'alone';
            PHP);

        Requests::get('http://localhost/', [], [
            'filename' => $file,
            'timeout' => 30,
        ] + $this->getOptions());

        $this->assertStringEqualsFile($file, str_repeat('a', 10000) . 'end');
    }

    public function testTheFileIsClosedAfterAFailure(): void
    {
        $this->createTestFile('index', '<?php header("Content-Length: 10"); echo "a";');
        $file = new SplFileInfo($this->tempDir . '/download');

        try {
            Requests::get('http://localhost/', [], [
                'filename' => $file,
            ] + $this->getOptions());
            $this->fail('An exception was expected.');
        } catch (Exception $e) {
            // Its trace holds what holds the file
            $openFiles = array_map(static fn ($stream): string => stream_get_meta_data($stream)['uri'] ?? '', get_resources('stream'));
            $this->assertSame('httpclient', $e->getType());
            $this->assertNotContains((string) $file, $openFiles);
        }

        $this->assertStringEqualsFile((string) $file, 'a');
    }

    public function testAFileThatCanNotBeWritten(): void
    {
        $this->createTestFile('index', '<?php touch(dirname(__DIR__) . "/started");');

        try {
            Requests::get('http://localhost/', [], [
                'filename' => $this->tempDir . '/missing/download',
            ] + $this->getOptions());
            $this->fail('An exception was expected.');
        } catch (Exception $e) {
            $this->assertSame('fopen', $e->getType());
            $this->assertStringContainsString('No such file or directory', $e->getMessage());
        }

        $this->assertFileDoesNotExist($this->tempDir . '/started');
    }

    /**
     * Both transports of Requests read a response to its end, and drop what is over the limit.
     */
    public function testMaxBytes(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            foreach (['abcde', 'fghij'] as $part) {
                echo $part;
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
                usleep(50000);
            }
            touch(dirname(__DIR__) . '/end');
            PHP);
        $file = $this->tempDir . '/download';
        $progress = [];
        $hooks = new Hooks();
        $hooks->register('request.progress', static function (string $data, int $size, int|float|false $limit) use (&$progress): void {
            $progress[] = [$size, $limit];
        });
        $transport = $this->createTransport();
        $options = [
            'transport' => $transport,
            'hooks' => $hooks,
        ];

        $this->assertSame('abcdefg', Requests::get('http://localhost/', [], $options + [
            'max_bytes' => 7,
        ])->body);
        $this->assertFileExists($this->tempDir . '/end');
        $this->assertSame(7, $transport->info['size_download']);
        $this->assertSame([[0, 7], [5, 7]], $progress);

        $progress = [];
        Requests::get('http://localhost/', [], $options + [
            'max_bytes' => 5,
            'filename' => $file,
        ]);
        $this->assertStringEqualsFile($file, 'abcde');
        $this->assertSame([0, 5], $progress[0]);

        $progress = [];
        $this->assertSame('abcdefghij', Requests::get('http://localhost/', [], $options + [
            'max_bytes' => 100,
        ])->body);
        $this->assertSame('abcdefghij', Requests::get('http://localhost/', [], $options)->body);
        $this->assertSame('abcdef', Requests::get('http://localhost/', [], $options + [
            'max_bytes' => 1.5 * 4,
        ])->body);
        $this->assertContains([0, false], $progress);
    }

    /**
     * Like the cURL transport, that never waits for less than a second.
     */
    #[TestWith([0.01, 1])]
    #[TestWith([0, 1])]
    #[TestWith([1.5, 1.5])]
    public function testTimeout(int|float $timeout, int|float $seconds): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(30);');

        try {
            Requests::get('http://localhost/', [], [
                'timeout' => $timeout,
            ] + $this->getOptions());
            $this->fail('An exception was expected.');
        } catch (Exception $e) {
            $this->assertSame('timeout', $e->getType());
            $this->assertSame(sprintf('The request took more than %s seconds.', $seconds), $e->getMessage());
            $this->assertInstanceOf(TimeoutException::class, $e->getData());
        }
    }

    public function testATimeoutThatIsNotANumber(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The timeout must be a positive number of seconds');

        Requests::get('http://localhost/', [], [
            'timeout' => INF,
        ] + $this->getOptions());
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideFailures')]
    public function testAFailureIsAnExceptionOfRequests(string $url, array $headers, string $script, string $message): void
    {
        $this->createTestFile('index', $script);

        try {
            Requests::get($url, $headers, $this->getOptions());
            $this->fail('An exception was expected.');
        } catch (Exception $e) {
            $this->assertSame('httpclient', $e->getType());
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertInstanceOf(\Exception::class, $e->getData());
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, string}>
     */
    public static function provideFailures(): iterable
    {
        yield 'response that is not complete' => ['http://localhost/', [], '<?php header("Content-Length: 10"); echo "a";', 'The response ended'];
        yield 'header with a line break' => ['http://localhost/', [
            'X-A' => "a\r\nX-B: c",
        ], '', 'must not contain a CR, LF or NUL character'];
        yield 'headers that PHP refuses' => ['http://localhost/', [
            'X-A' => str_repeat('a', 100000),
        ], '', ''];
        yield 'port' => ['http://localhost:70000/', [], '', 'port'];
    }

    public function testADocumentRootThatDoesNotExist(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('does not exist');

        Requests::get('http://localhost/', [], [
            'transport' => Cli::create($this->tempDir . '/missing'),
        ]);
    }

    /**
     * The script runs to its end, with the timeout of the client: 0.01 is what WordPress gives for wp-cron.php.
     */
    public function testARequestWithoutBlocking(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            echo 'start';
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
            usleep(1500000);
            echo 'end';
            file_put_contents(dirname(__DIR__) . '/end', $_POST['a']);
            PHP);
        $calls = [];

        $response = Requests::post('http://localhost/', [], [
            'a' => 'b',
        ], [
            'blocking' => false,
            'timeout' => 0.01,
            'filename' => $this->tempDir . '/download',
            'hooks' => $this->createHooks($calls),
        ] + $this->getOptions());

        $this->assertStringEqualsFile($this->tempDir . '/end', 'b');
        $this->assertEquals(new RequestsResponse(), $response);
        // As the real transports: the headers are empty, and the body goes nowhere
        $this->assertSame(['cli.before_request', 'fsockopen.after_headers', 'cli.before_send', 'cli.after_send', 'cli.after_request'], array_column($calls, 0));
        $this->assertSame('startend', $calls[3][1]->getContent());
        $this->assertSame(['', []], array_slice($calls[4], 1));
        $this->assertFileDoesNotExist($this->tempDir . '/download');
    }

    public function testAFailureOfARequestWithoutBlockingIsNotReported(): void
    {
        $this->createTestFile('index', '<?php header("Content-Length: 10"); echo "a"; touch(dirname(__DIR__) . "/end");');

        $response = Requests::get('http://localhost/', [], [
            'blocking' => false,
        ] + $this->getOptions());

        $this->assertEquals(new RequestsResponse(), $response);
        $this->assertFileExists($this->tempDir . '/end');
    }

    public function testTheHooks(): void
    {
        $this->createTestFile('index', '<?php error_log("message"); echo "body";');
        $calls = [];

        $response = Requests::post('http://localhost/', [
            'X-A' => '1',
        ], [
            'a' => 'b',
        ], [
            'hooks' => $this->createHooks($calls),
        ] + $this->getOptions());

        $this->assertSame([
            'cli.before_request', 'fsockopen.after_headers', 'cli.before_send', 'request.progress', 'cli.after_send', 'cli.after_request',
        ], array_column($calls, 0));
        $this->assertSame(['http://localhost/', [
            'X-A' => '1',
        ], [
            'a' => 'b',
        ]], array_slice($calls[0], 1, 3));
        $this->assertSame('POST', $calls[0][4]['type']);
        $this->assertStringStartsWith("POST / HTTP/1.1\r\n", $calls[1][1]);
        $this->assertStringEndsWith("X-A: 1\r\n", $calls[1][1]);
        $this->assertInstanceOf(Request::class, $calls[2][1]);
        $this->assertSame(['POST', 'http://localhost/', 'a=b'], [$calls[2][1]->method, $calls[2][1]->url, $calls[2][1]->body]);
        $this->assertSame(['body', 0, false], array_slice($calls[3], 1));
        $this->assertInstanceOf(Response::class, $calls[4][1]);
        $this->assertSame([200, 'body'], [$calls[4][1]->getStatusCode(), $calls[4][1]->getContent()]);
        $this->assertStringContainsString('message', $calls[4][1]->getErrorOutput());
        $this->assertSame($response->raw, $calls[5][1]);
        $this->assertSame(200, $calls[5][2]['http_code']);
    }

    public function testAHookCanChangeTheRequestAndTheResponse(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["REQUEST_URI"], $_POST, $_SERVER["HTTP_X_A"], $_SERVER["HTTP_X_B"], $_SERVER["HTTP_X_C"], $_SERVER["HTTP_USER_AGENT"]]);');
        $hooks = new Hooks();
        $hooks->register('cli.before_request', static function (string &$url, array &$headers, array &$data, array &$options): void {
            $url .= 'changed';
            $headers['X-A'] = 'a';
            $data['b'] = 'c';
            $options['useragent'] = 'hook';
        });
        $hooks->register('fsockopen.after_headers', static function (string &$out): void {
            $out .= "X-B: b: c\r\n";
        });
        $hooks->register('cli.before_send', static function (Request &$request): void {
            $request = $request->withHeader('X-C', 'c');
        });
        $hooks->register('cli.after_request', static function (string &$headers): void {
            $headers = str_replace("\r\n\r\n", "\r\nX-D: d\r\n\r\n", $headers);
        });

        $response = Requests::post('http://localhost/', [], [
            'a' => 'b',
        ], [
            'hooks' => $hooks,
        ] + $this->getOptions());

        $this->assertSame('["\/changed",{"a":"b","b":"c"},"a","b: c","c","hook"]', $response->body);
        $this->assertSame('d', $response->headers['X-D']);
    }

    public function testAnExceptionOfAHookIsNotChanged(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' echo str_repeat("a", 10000); while (ob_get_level() > 0) { ob_end_flush(); } flush(); sleep(30);');
        $exception = new RuntimeException('From the hook');
        $hooks = new Hooks();
        $hooks->register('request.progress', static function () use ($exception): void {
            throw $exception;
        });

        try {
            Requests::get('http://localhost/', [], [
                'hooks' => $hooks,
            ] + $this->getOptions());
            $this->fail('An exception was expected.');
        } catch (RuntimeException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertNothingIsLeft();
    }

    public function testTheTransportOnlyKnowsTheLastRequest(): void
    {
        $this->createTestFile('index', '<?php echo "a";');
        $transport = $this->createTransport();
        $options = [
            'transport' => $transport,
        ];

        Requests::get('http://user:p%40ss@localhost/?a=b@c', [], $options);
        $this->assertSame('http://localhost/?a=b@c', $transport->info['url']);
        $this->assertStringEndsWith("\r\n\r\na", $transport->headers);

        Requests::get('http://localhost/', [], $options + [
            'blocking' => false,
        ]);
        $this->assertSame([[], ''], [$transport->info, $transport->headers]);
    }

    public function testAHookCanUseTheTransport(): void
    {
        $this->createTestFile('index', '<?php echo $_GET["n"];');
        $options = $this->getOptions();
        $hooks = new Hooks();
        $bodies = [];
        foreach (['request.progress', 'cli.after_request'] as $name) {
            $hooks->register($name, static function () use ($options, &$bodies): void {
                $bodies[] = Requests::get('http://localhost/?n=2', [], $options)->body;
            });
        }

        $bodies[] = Requests::get('http://localhost/?n=1', [], $options + [
            'hooks' => $hooks,
        ])->body;

        $this->assertSame(['2', '2', '1'], $bodies);
        $this->assertStringEndsWith('1', $options['transport']->headers);
    }

    public function testRequestMultiple(): void
    {
        $this->createTestFile('index', '<?php http_response_code((int) ($_GET["status"] ?? 200)); echo $_SERVER["REQUEST_METHOD"], $_SERVER["HTTP_X_A"] ?? "", $_POST["a"] ?? "", $_GET["a"] ?? "";');
        $this->createTestFile('redirect', '<?php header("Location: /?a=target");');
        $this->createTestFile('truncated', '<?php header("Content-Length: 10"); echo "a";');
        $file = $this->tempDir . '/download';

        $responses = Requests::request_multiple([
            'post' => [
                'url' => 'http://localhost/',
                'headers' => [
                    'X-A' => 'header',
                ],
                'data' => [
                    'a' => 'data',
                ],
                'type' => 'POST',
            ],
            'refused' => [
                'url' => 'http://localhost/',
                'headers' => [
                    'X-A' => "a\r\nb",
                ],
            ],
            'truncated' => [
                'url' => 'http://localhost/truncated.php',
            ],
            'missing' => [
                'url' => 'http://localhost/?status=404',
            ],
            'redirect' => [
                'url' => 'http://localhost/redirect.php',
            ],
            'without blocking' => [
                'url' => 'http://localhost/',
                'options' => [
                    'blocking' => false,
                ],
            ],
            'file' => [
                'url' => 'http://localhost/?a=file',
                'options' => [
                    'filename' => $file,
                ],
            ],
        ], $this->getOptions());

        $results = array_map(
            static fn (object $response): array => $response instanceof RequestsResponse ? [$response->status_code, $response->body] : [$response::class, $response->getType()],
            $responses
        );
        $this->assertSame([
            'post' => [200, 'POSTheaderdata'],
            'refused' => [Exception::class, 'httpclient'],
            'truncated' => [Exception::class, 'httpclient'],
            'missing' => [404, 'GET'],
            'redirect' => [200, 'GETtarget'],
            'without blocking' => [false, ''],
            'file' => [200, ''],
        ], $results);
        $this->assertStringEqualsFile($file, 'GETfile');
    }

    public function testMultipleRequestsOverlap(): void
    {
        // Each one waits for the others
        $this->createTestFile('index', <<<'PHP'
            <?php
            touch(dirname(__DIR__) . '/started-' . $_GET['n']);
            for ($i = 0; $i < 1000 && count(glob(dirname(__DIR__) . '/started-*')) < 3; $i++) {
                usleep(10000);
            }
            echo $i < 1000 ? 'together' : 'alone';
            PHP);
        $requests = [];
        foreach ([1, 2, 3] as $n) {
            $requests[] = [
                'url' => 'http://localhost/?n=' . $n,
            ];
        }

        $responses = Requests::request_multiple($requests, [
            'timeout' => 60,
        ] + $this->getOptions());

        $this->assertSame(['together', 'together', 'together'], array_column($responses, 'body'));
    }

    public function testTheRequestsAboveTheLimitOfTheClientWaitForTheirTurn(): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $requests = array_map(static fn (int $n): array => [
            'url' => 'http://localhost/?n=' . $n,
            // Nobody gets its response, but it has its turn too
            'options' => [
                'blocking' => $n !== 5,
            ],
        ], range(0, 11));

        $responses = Requests::request_multiple($requests, [
            'transport' => new Cli(new Client($this->testDocumentRoot, maxHostConnections: 3)),
        ]);

        // Requests takes "0" for an empty body
        $this->assertSame(['', '1', '2', '3', '4', '', '6', '7', '8', '9', '10', '11'], array_column($responses, 'body'));
        $this->assertRanInTurn(3, 12);
    }

    /**
     * The limit is longer than a request, and shorter than all of them.
     */
    public function testTheTimeoutDoesNotCountTheWait(): void
    {
        $this->createTestFile('index', '<?php usleep(500000); echo "ok";');

        $responses = Requests::request_multiple(array_fill(0, 9, [
            'url' => 'http://localhost/',
        ]), [
            'timeout' => 4,
            'transport' => new Cli(new Client($this->testDocumentRoot, maxHostConnections: 1)),
        ]);

        $this->assertSame(array_fill(0, 9, 'ok'), array_column($responses, 'body'));
    }

    /**
     * Requests sends the next one from this hook when a response is a redirect.
     */
    public function testAHookCanSendAnotherRequestWhateverTheLimit(): void
    {
        $this->failAfter(60);
        $this->createTestFile('index', '<?php echo $_GET["n"];');
        $options = [
            'transport' => new Cli(new Client($this->testDocumentRoot, maxHostConnections: 1)),
        ];
        $hooks = new Hooks();
        $inner = [];
        foreach (['request.progress', 'cli.after_send'] as $name) {
            $hooks->register($name, static function () use ($name, $options, &$inner): void {
                $inner[$name] = Requests::get('http://localhost/?n=inner', [], $options)->body;
            });
        }

        $responses = Requests::request_multiple([
            [
                'url' => 'http://localhost/?n=1',
                'options' => [
                    'hooks' => $hooks,
                ],
            ],
            [
                'url' => 'http://localhost/?n=2',
            ],
        ], $options);

        $this->assertSame(['1', '2'], array_column($responses, 'body'));
        $this->assertSame([
            'request.progress' => 'inner',
            'cli.after_send' => 'inner',
        ], $inner);
    }

    /**
     * As the cURL transport, that tells the end of each request when it happens. The responses are in the order of the
     * requests all the same.
     */
    public function testAResponseIsCompleteBeforeTheOnesThatTakeLonger(): void
    {
        $this->createTestFile('slow', <<<'PHP'
            <?php
            for ($i = 0; $i < 1000 && ! is_file(dirname(__DIR__) . '/complete'); $i++) {
                usleep(10000);
            }
            echo $i < 1000 ? 'slow' : 'alone';
            PHP);
        $this->createTestFile('fast', '<?php echo "fast";');
        $completed = [];

        $responses = Requests::request_multiple([
            'slow' => [
                'url' => 'http://localhost/slow.php',
            ],
            'fast' => [
                'url' => 'http://localhost/fast.php',
            ],
        ], [
            'timeout' => 60,
            'complete' => function (RequestsResponse $response, string $id) use (&$completed): void {
                $completed[$id] = $response->body;
                touch($this->tempDir . '/complete');
            },
        ] + $this->getOptions());

        $this->assertSame([
            'fast' => 'fast',
            'slow' => 'slow',
        ], $completed);
        $this->assertSame(['slow', 'fast'], array_keys($responses));
    }

    public function testTheHooksOfMultipleRequests(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $this->createTestFile('truncated', '<?php header("Content-Length: 10"); echo "a";');
        $calls = [];
        $hooks = $this->createHooks($calls, ['transport.internal.parse_response', 'transport.internal.parse_error', 'multiple.request.complete']);
        $requests = [
            'first' => [
                'url' => 'http://localhost/',
                'headers' => [],
                'data' => [],
                'options' => [
                    'hooks' => $hooks,
                ] + Requests::OPTION_DEFAULTS,
            ],
        ];
        $transport = $this->createTransport();

        // Without the hook of Requests that parses it, a response stays a string and is not complete
        $responses = $transport->request_multiple($requests, []);

        $this->assertSame([['transport.internal.parse_response', $responses['first'], $requests['first']]], $calls);
        $this->assertStringEndsWith("\r\n\r\nbody", $responses['first']);

        // One before PHP starts, the other one after
        foreach (['not a URL', 'http://localhost/truncated.php'] as $url) {
            $calls = [];
            $requests['first']['url'] = $url;
            $exception = $transport->request_multiple($requests, [])['first'];

            $this->assertInstanceOf(Exception::class, $exception);
            $this->assertSame([
                ['transport.internal.parse_error', $exception, $requests['first']],
                ['multiple.request.complete', $exception, 'first'],
            ], $calls);
        }

        $this->assertSame([], $transport->request_multiple([], []));
    }

    public function testAnExceptionOfACompleteHookStopsTheOtherRequests(): void
    {
        $this->createTestFile('slow', '<?php ' . self::REMEMBER . ' sleep(30);');
        $this->createTestFile('fast', '<?php while (! is_file(dirname(__DIR__) . "/directory")) { usleep(10000); clearstatcache(); }');

        try {
            Requests::request_multiple([
                [
                    'url' => 'http://localhost/slow.php',
                ],
                [
                    'url' => 'http://localhost/fast.php',
                ],
            ], [
                'timeout' => 60,
                'complete' => static function (): void {
                    throw new RuntimeException('From the hook');
                },
            ] + $this->getOptions());
            $this->fail('An exception was expected.');
        } catch (RuntimeException $e) {
            $this->assertSame('From the hook', $e->getMessage());
        }
        // Its trace can hold the arguments of the functions
        unset($e);

        $this->assertNothingIsLeft();
    }

    #[TestWith([[]])]
    #[TestWith([[
        Capability::SSL => true,
    ]])]
    #[TestWith([[
        Capability::SSL => false,
    ]])]
    public function testItCanAlwaysBeUsed(array $capabilities): void
    {
        $this->assertTrue(Cli::test($capabilities));
    }

    #[RunInSeparateProcess]
    public function testRequestsCreatesTheTransport(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        Cli::setDefaultClient(new Client($this->testDocumentRoot));

        $this->assertSame('ok', Requests::get('http://localhost/', [], [
            'transport' => Cli::class,
        ])->body);

        // Requests takes the first transport that works, and its own ones come before
        (new ReflectionProperty(Requests::class, 'transports'))->setValue(null, [
            'missing' => 'missing',
        ]);
        Requests::add_transport(Cli::class);

        $this->assertSame('ok', Requests::get('http://localhost/')->body);
        $this->assertSame('ok', Requests::get('https://localhost/')->body);
    }

    #[RunInSeparateProcess]
    public function testItNeedsAClient(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('setDefaultClient()');

        new Cli();
    }

    #[RunInSeparateProcess]
    public function testTheGivenClientWinsOverTheDefaultOne(): void
    {
        $this->createTestFile('index', '<?php echo "default";');
        $this->createTestFile('page', '<?php echo "given";');
        Cli::setDefaultClient(new Client($this->testDocumentRoot));

        foreach ([$this->createTransport('page.php'), Cli::create($this->testDocumentRoot, 'page.php'), Cli::createFromClient(new Client($this->testDocumentRoot, 'page.php'))] as $transport) {
            $this->assertSame('given', Requests::get('http://localhost/', [], [
                'transport' => $transport,
            ])->body);
        }
    }

    /**
     * @param array<mixed> $arguments
     */
    #[TestWith([[12345], '$url'])]
    #[TestWith([['http://localhost/', 'invalid'], '$headers'])]
    #[TestWith([['http://localhost/', [], new stdClass()], '$data'])]
    #[TestWith([['http://localhost/', [], [], 'invalid'], '$options'])]
    public function testRequestRefusesAnArgumentOfAnotherType(array $arguments, string $name): void
    {
        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage($name);

        $this->createTransport()->request(...$arguments);
    }

    /**
     * @param array<mixed> $arguments
     */
    #[TestWith([['invalid', []], '$requests'])]
    #[TestWith([[[[]], 'invalid'], '$options'])]
    public function testRequestMultipleRefusesAnArgumentOfAnotherType(array $arguments, string $name): void
    {
        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage($name);

        $this->createTransport()->request_multiple(...$arguments);
    }

    public function testTheOptionsAreOptional(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');

        $this->assertStringEndsWith("\r\n\r\nok", $this->createTransport()->request('http://localhost/', [], null));
    }

    private function createTransport(string $file = 'index.php'): Cli
    {
        return new Cli(new Client($this->testDocumentRoot, $file));
    }

    /**
     * @return array{transport: Cli}
     */
    private function getOptions(): array
    {
        return [
            'transport' => $this->createTransport(),
        ];
    }

    /**
     * @param list<array<mixed>> $calls Gets the name and the arguments of each hook
     * @param list<string> $names
     */
    private function createHooks(array &$calls, array $names = [
        'cli.before_request', 'cli.before_send', 'cli.after_send', 'cli.after_request', 'fsockopen.after_headers', 'request.progress',
    ]): Hooks
    {
        $hooks = new Hooks();

        foreach ($names as $name) {
            $hooks->register($name, static function (mixed ...$arguments) use ($name, &$calls): void {
                $calls[] = [$name, ...$arguments];
            });
        }

        return $hooks;
    }

    /**
     * @return array<string, mixed>
     */
    private static function expectUser(string $user, string $password): array
    {
        return [
            'headers' => self::sortHeaders([
                'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($user . ':' . $password),
            ]),
            'user' => [$user, $password],
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function sortHeaders(array $headers): array
    {
        $headers += self::DEFAULT_HEADERS;
        ksort($headers);

        return $headers;
    }
}
