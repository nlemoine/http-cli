<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use BadMethodCallException;
use InvalidArgumentException;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\RequestFactory;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Response\PendingResponse;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class ClientSendTest extends AbstractHttpCliTestCase
{
    /**
     * A client with it can only answer without PHP.
     */
    private const string NO_PHP = 'there-is-no-php-here';

    private string $callerDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->callerDirectory = (string) getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->callerDirectory);

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideRequests')]
    public function testTheScriptGetsTheRequest(Request $request, array $expected): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            http_response_code(201);
            header('X-A: 1');
            error_log('message');
            echo json_encode([
                'method' => $_SERVER['REQUEST_METHOD'],
                'uri' => $_SERVER['REQUEST_URI'],
                'get' => $_GET,
                'post' => $_POST,
                'cookie' => $_COOKIE,
                'files' => array_map(static fn (array $file): array => [$file['name'], $file['type'], file_get_contents($file['tmp_name'])], $_FILES),
                'input' => file_get_contents('php://input'),
                'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
            ]);
            PHP);

        $response = $this->createClient()->send($request);

        $this->assertSame([
            'method' => 'GET',
            'uri' => '/',
            'get' => [],
            'post' => [],
            'cookie' => [],
            'files' => [],
            'input' => '',
            'authorization' => null,
            ...$expected,
        ], json_decode($response->getContent(), true));
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('Created', $response->getReasonPhrase());
        $this->assertContains('X-A: 1', $response->getHeaders());
        $this->assertStringContainsString('message', $response->getErrorOutput());
        $this->assertNull($response->getSession());
    }

    /**
     * @return iterable<string, array{Request, array<string, mixed>}>
     */
    public static function provideRequests(): iterable
    {
        yield 'GET' => [new Request('GET', 'http://example.com/a%20b?c[]=d', [['Cookie', 'e=f%20g']]), [
            'uri' => '/a%20b?c[]=d',
            'get' => [
                'c' => ['d'],
            ],
            'cookie' => [
                'e' => 'f g',
            ],
        ]];
        yield 'form' => [new Request('POST', '/', [['Content-Type', 'application/x-www-form-urlencoded']], 'a[b]=c'), [
            'method' => 'POST',
            'post' => [
                'a' => [
                    'b' => 'c',
                ],
            ],
            'input' => 'a[b]=c',
        ]];
        yield 'raw PUT' => [new Request('PUT', '/', [['Content-Type', 'application/x-www-form-urlencoded']], 'a=b'), [
            'method' => 'PUT',
            'input' => 'a=b',
        ]];
        yield 'multipart form' => [RequestFactory::fromOptions('POST', '/', new RequestOptions(multipart: [
            [
                'name' => 'a[b]',
                'contents' => 'c',
            ],
            [
                'name' => 'file',
                'contents' => 'contents',
                'filename' => 'a.txt',
                'headers' => [
                    'Content-Type' => 'text/x-test',
                ],
            ],
        ])), [
            'method' => 'POST',
            'post' => [
                'a' => [
                    'b' => 'c',
                ],
            ],
            'files' => [
                'file' => ['a.txt', 'text/x-test', 'contents'],
            ],
        ]];
        yield 'encoded options' => [RequestFactory::fromOptions('POST', '/?a=1', new RequestOptions(
            query: [
                'b' => '2',
            ],
            cookies: [
                'c' => 'd e',
            ],
            json: [
                'f' => true,
            ],
            bearerToken: 'token',
        )), [
            'method' => 'POST',
            'uri' => '/?a=1&b=2',
            'get' => [
                'a' => '1',
                'b' => '2',
            ],
            'cookie' => [
                'c' => 'd e',
            ],
            'input' => '{"f":true}',
            'authorization' => 'Bearer token',
        ]];
    }

    #[DataProvider('providePaths')]
    public function testWhatAnswersAPath(string $path, int $statusCode, string $content): void
    {
        $this->createDirectory('admin');
        $this->createDirectory('empty');
        foreach (['index', 'page', 'admin/index'] as $name) {
            $this->createTestFile($name, sprintf('<?php echo "%s ", $_SERVER["PATH_INFO"] ?? "";', $name));
        }
        file_put_contents($this->testDocumentRoot . '/admin/app.css', 'css');
        file_put_contents($this->testDocumentRoot . '/a.txt', 'text');

        $response = $this->createClient(staticFiles: new StaticFiles())->send(new Request('GET', $path));

        $this->assertSame([$statusCode, $content], [$response->getStatusCode(), $response->getContent()]);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function providePaths(): iterable
    {
        yield 'script' => ['/page.php', 200, 'page '];
        yield 'script of a whole URL' => ['http://example.com/page.php?a=/b.txt', 200, 'page '];
        yield 'script with a path after it' => ['/page.php/a.txt', 200, 'page /a.txt'];
        yield 'missing script' => ['/missing.php', 404, "File not found.\n"];
        yield 'above the document root' => ['/../page.php', 404, "File not found.\n"];
        yield 'index of a directory' => ['/admin/', 200, 'admin/index '];
        yield 'directory without the slash' => ['/admin', 200, 'index '];
        yield 'directory without an index' => ['/empty/', 200, 'index '];
        yield 'static file' => ['/admin/app.css', 200, 'css'];
        yield 'static file of a whole URL' => ['http://example.com/a.txt?a=/page.php', 200, 'text'];
        yield 'anything else' => ['/missing.txt', 200, 'index '];
    }

    #[TestWith(['page.php', '/', 'page'])]
    #[TestWith(['page.php', '/missing', 'page'])]
    #[TestWith([null, '/', 'index'])]
    public function testTheFrontController(?string $frontController, string $path, string $content): void
    {
        foreach (['index', 'page'] as $name) {
            $this->createTestFile($name, sprintf('<?php echo "%s";', $name));
        }

        $this->assertSame($content, $this->createClient($frontController)->send(new Request('GET', $path))->getContent());
    }

    public function testAStaticFileNeedsNoPhp(): void
    {
        file_put_contents($this->testDocumentRoot . '/a.txt', 'text');
        $client = $this->createClient(server: new BuiltInServer(self::NO_PHP), staticFiles: new StaticFiles());

        [$response, $calls] = $this->startWithoutPhp($client, new Request('GET', '/a.txt'));

        $this->assertSame([200, 'OK', ''], [$response->getStatusCode(), $response->getReasonPhrase(), $response->getContent()]);
        $this->assertSame(['Content-Type: text/plain; charset=UTF-8', 'Content-Length: 4'], array_slice($response->getHeaders(), 0, 2));
        $this->assertSame([[200, $response->getHeaders()], 'text'], $calls);

        $response = $client->send(new Request('HEAD', '/a.txt'));
        $this->assertSame('', $response->getContent());
        $this->assertContains('Content-Length: 4', $response->getHeaders());
        $this->assertNull($response->getSession());
        // A method is case-sensitive: this one is for the front controller, which is missing
        $this->assertSame(404, $client->send(new Request('get', '/a.txt'))->getStatusCode());
    }

    /**
     * @param string|null $frontController Null when there is none
     */
    #[TestWith(['/missing.php', 'index.php'])]
    #[TestWith(['/', 'missing.php'])]
    #[TestWith(['/missing', null])]
    #[TestWith(['/a%0D%0AX-B:%201%00.php', 'index.php'])]
    public function testAMissingScriptNeedsNoPhp(string $path, ?string $frontController): void
    {
        $client = $this->createClient($frontController, server: new BuiltInServer(self::NO_PHP));

        [$response, $calls] = $this->startWithoutPhp($client, new Request('GET', $path));

        $this->assertSame([404, 'Not Found', ''], [$response->getStatusCode(), $response->getReasonPhrase(), $response->getContent()]);
        $this->assertSame(['Content-Type: text/plain; charset=UTF-8'], $response->getHeaders());
        $this->assertSame([[404, $response->getHeaders()], "File not found.\n"], $calls);
        $this->assertSame('', $client->send(new Request('HEAD', $path))->getContent());
    }

    public function testAScriptThatCanNotBeReadNeedsNoPhp(): void
    {
        $file = $this->createTestFile('index', '');
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('File permissions are not enforced');
        }
        chmod($file, 0000);

        [$response, $calls] = $this->startWithoutPhp($this->createClient(server: new BuiltInServer(self::NO_PHP)), new Request('GET', '/'));

        $this->assertSame([403, 'Forbidden', ''], [$response->getStatusCode(), $response->getReasonPhrase(), $response->getContent()]);
        $this->assertSame(['Content-Type: text/plain; charset=UTF-8'], $response->getHeaders());
        $this->assertSame([[403, $response->getHeaders()], "Access denied.\n"], $calls);
    }

    public function testThereMustBeAPhpToRunAScript(): void
    {
        $this->createTestFile('index', '');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/' . self::NO_PHP . '|not recognized|could not receive the request/');

        $this->createClient(server: new BuiltInServer(self::NO_PHP))->send(new Request('GET', '/'));
    }

    public function testADocumentRootThatDoesNotExist(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist or is not a directory.');

        (new Client($this->tempDir . '/missing'))->send(new Request('GET', '/'));
    }

    public function testRefusesARequestThatPhpWouldRefuse(): void
    {
        $this->createTestFile('index', '');

        $this->expectException(InvalidArgumentException::class);

        $this->createClient()->start(new Request('GET', '/', [['X-A', str_repeat('a', 100000)]]));
    }

    public function testResponsesProgressTogether(): void
    {
        // Each one waits for the other
        $this->createTestFile('index', <<<'PHP'
            <?php
            touch(dirname(__DIR__) . '/' . $_GET['name']);
            for ($i = 0; $i < 1000 && ! is_file(dirname(__DIR__) . '/' . $_GET['other']); $i++) {
                usleep(10000);
            }
            echo $_GET['name'], $i < 1000 ? '' : ' alone';
            PHP);
        $client = $this->createClient();

        $first = $client->start(new Request('GET', '/?name=a&other=b'));
        $second = $client->start(new Request('GET', '/?name=b&other=a'));

        $this->assertFalse($first->isTerminated());
        $this->assertFalse($first->wait(0.0));
        $this->assertSame('b', $second->getResponse()->getContent());
        $this->assertSame('a', $first->getResponse()->getContent());
    }

    #[TestWith([null, 6])]
    #[TestWith([2, 2])]
    public function testTheRequestsAboveTheLimitWaitForTheirTurn(?int $maxHostConnections, int $limit): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $client = $maxHostConnections === null ? new Client($this->testDocumentRoot) : new Client($this->testDocumentRoot, maxHostConnections: $maxHostConnections);
        $responses = array_map(static fn (int $n): PendingResponse => $client->start(new Request('GET', '/?n=' . $n)), range(0, 11));

        $this->assertNotNull($responses[$limit - 1]->getStartTime());
        $this->assertNull($responses[$limit]->getStartTime());
        foreach (array_reverse($responses, true) as $n => $response) {
            $this->assertSame((string) $n, $response->getResponse()->getContent());
        }
        $this->assertRanInTurn($limit, 12);
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testTheLimitIsAtLeastOne(int $maxHostConnections): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The maximum number of connections must be at least 1.');

        new Client($this->testDocumentRoot, maxHostConnections: $maxHostConnections);
    }

    public function testAResponseThatNobodyWaitsForLosesItsTurn(): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $client = new Client($this->testDocumentRoot, maxHostConnections: 1);
        $first = $client->start(new Request('GET', '/?n=0'));
        $dropped = $client->start(new Request('GET', '/?n=dropped'));
        $last = $client->start(new Request('GET', '/?n=1'));

        unset($dropped);

        $this->assertSame('1', $last->getResponse()->getContent());
        $this->assertSame('0', $first->getResponse()->getContent());
        $this->assertRanInTurn(1, 2);
    }

    public function testAResponseDoesNotNeedItsClient(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');

        $pending = $this->createClient()->start(new Request('GET', '/'));

        $this->assertSame('ok', $pending->getResponse()->getContent());
    }

    #[TestWith(['cancel'])]
    #[TestWith(['drop'])]
    public function testARequestThatIsGivenUpLeavesNothing(string $end): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(30);');
        $client = $this->createClient();
        $pending = $client->start(new Request('GET', '/'), new TransferOptions(session: [], onBody: static function (): void {
        }));
        while (! is_file($this->tempDir . '/directory') && ! $pending->wait(0.1)) {
            clearstatcache();
        }
        $this->assertFalse($pending->isTerminated());

        if ($end === 'cancel') {
            $pending->cancel();
        } else {
            unset($pending);
        }

        $this->assertNothingIsLeft();
        $this->assertSame(404, $client->send(new Request('GET', '/missing.php'))->getStatusCode());
        if (isset($pending)) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage('The request was canceled.');
            $pending->getResponse();
        }
    }

    public function testNoProcessIsLeftBetweenTwoRequests(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' echo dirname(ini_get("session.save_path"));');
        $client = $this->createClient();

        $directory = $client->send(new Request('GET', '/'))->getContent();

        $this->assertNothingIsLeft();
        $this->assertDirectoryExists($directory);
        unset($client);
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function testTheCallbacksGetTheResponseWhileItArrives(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            header('X-A: 1');
            foreach (['headers', 'body'] as $name) {
                echo str_repeat($name[0], 10000);
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
                for ($i = 0; $i < 1000 && ! is_file(dirname(__DIR__) . '/' . $name); $i++) {
                    usleep(10000);
                }
            }
            echo $i;
            PHP);
        $content = '';

        $response = $this->createClient()->send(new Request('GET', '/'), new TransferOptions(
            onHeaders: function (int $statusCode, array $headers): void {
                $this->assertSame(200, $statusCode);
                $this->assertContains('X-A: 1', $headers);
                touch($this->tempDir . '/headers');
            },
            onBody: function (string $part) use (&$content): void {
                $content .= $part;
                if (str_contains($content, 'b')) {
                    touch($this->tempDir . '/body');
                }
            },
        ));

        $this->assertSame('', $response->getContent());
        $this->assertStringStartsWith(str_repeat('h', 10000) . str_repeat('b', 10000), $content);
        $this->assertLessThan(1000, (int) substr($content, 20000));
    }

    public function testACallbackCanUseTheClient(): void
    {
        $this->createTestFile('index', '<?php echo $_GET["n"];');
        $client = $this->createClient();
        $contents = [];

        $client->send(new Request('GET', '/?n=1'), new TransferOptions(onBody: static function (string $part) use ($client, &$contents): void {
            $contents[] = $part;
            $contents[] = $client->send(new Request('GET', '/?n=2'))->getContent();
        }));

        $this->assertSame(['1', '2'], $contents);
    }

    public function testAGivenSession(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            session_name('NAME');
            session_set_cookie_params(['path' => '/admin', 'httponly' => true]);
            session_start();
            $_SESSION['count']++;
            session_write_close();
            PHP);

        $response = $this->createClient()->send(new Request('GET', '/'), new TransferOptions(session: [
            'count' => 1,
        ]));

        $this->assertSame([
            'count' => 2,
        ], $response->getSession());
        $this->assertMatchesRegularExpression('/^Set-Cookie: NAME=[^;]+; path=\/admin; HttpOnly/mi', implode("\n", $response->getHeaders()));
    }

    #[TestWith(['/missing.php'])]
    #[TestWith(['/a.txt'])]
    public function testAGivenSessionThatNoScriptUses(string $path): void
    {
        file_put_contents($this->testDocumentRoot . '/a.txt', 'text');
        $session = [
            'a' => 1,
        ];

        $response = $this->createClient(server: new BuiltInServer(self::NO_PHP), staticFiles: new StaticFiles())->send(new Request('GET', $path), new TransferOptions(session: $session));

        $this->assertSame($session, $response->getSession());
    }

    public function testPhpKeepsTheSessionForTheNextRequestsOfTheClient(): void
    {
        $this->createTestFile('index', '<?php session_start(); echo $_SESSION["count"] = ($_SESSION["count"] ?? 0) + 1;');
        $client = $this->createClient();

        $first = $client->send(new Request('GET', '/'));
        $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/m', implode("\n", $first->getHeaders()), $matches));
        $second = $client->send(new Request('GET', '/', [['Cookie', $matches[1]]]));

        $this->assertSame(['1', '2'], [$first->getContent(), $second->getContent()]);
        $this->assertNull($second->getSession());
    }

    /**
     * The sessions are kept by the server, each client has its own document root.
     */
    public function testTwoClientsCanUseTheSameServer(): void
    {
        $server = new BuiltInServer();
        $clients = [];
        foreach (['a', 'b'] as $name) {
            $this->createDirectory($name);
            $this->createTestFile($name . '/index', '<?php session_start(); echo $_SESSION["a"] = ($_SESSION["a"] ?? "") . basename(__DIR__);');
            $clients[] = new Client($this->testDocumentRoot . '/' . $name, server: $server);
        }
        [$first, $second] = $clients;

        $response = $first->send(new Request('GET', '/'));
        unset($first, $clients);

        $this->assertSame('a', $response->getContent());
        $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/m', implode("\n", $response->getHeaders()), $matches));
        $this->assertSame('ab', $second->send(new Request('GET', '/', [['Cookie', $matches[1]]]))->getContent());
    }

    public function testACloneUsesTheSameServer(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            for ($i = 0; isset($_GET['wait']) && $i < 1000 && ! is_file(dirname(__DIR__) . '/done'); $i++) {
                usleep(10000);
            }
            echo ini_get('session.save_path');
            PHP);
        $client = $this->createClient();
        $clone = clone $client;

        $pending = $client->start(new Request('GET', '/?wait'));
        $directory = $clone->send(new Request('GET', '/'))->getContent();
        unset($clone);
        touch($this->tempDir . '/done');

        $this->assertSame($directory, $pending->getResponse()->getContent());
        $this->assertDirectoryExists($directory);
    }

    public function testCanNotBeSerialized(): void
    {
        $this->expectException(BadMethodCallException::class);

        serialize($this->createClient());
    }

    public function testTheParametersOfTheClient(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["SERVER_NAME"], $_SERVER["A"], isset($_SERVER["SERVER_PORT"]), getenv("B"), getenv("C"), ini_get("memory_limit")]);');
        putenv('C=c');

        try {
            $response = (new Client(
                $this->testDocumentRoot,
                serverParams: [
                    'SERVER_NAME' => 'other.example',
                    'A' => 'a',
                    'SERVER_PORT' => null,
                ],
                server: new BuiltInServer(PHP_BINARY, ['-d', 'memory_limit=99M'], [
                    'B' => 'b',
                    'C' => false,
                ]),
            ))->send(new Request('GET', '/'));
        } finally {
            putenv('C');
        }

        $this->assertSame(['other.example', 'a', false, 'b', false, '99M'], json_decode($response->getContent(), true));
    }

    public function testARelativeDocumentRootIsTheOneOfTheConstructor(): void
    {
        chdir($this->tempDir);
        $existing = new Client('public');
        $future = new Client('future');
        mkdir($this->tempDir . '/future');
        foreach (['public', 'future'] as $directory) {
            file_put_contents($this->tempDir . '/' . $directory . '/index.php', '<?php echo basename(__DIR__), " ", is_file($_SERVER["DOCUMENT_ROOT"] . "/index.php") ? "found" : "missing";');
        }
        chdir($this->callerDirectory);

        $this->assertSame('public found', $existing->send(new Request('GET', '/'))->getContent());
        $this->assertSame('future found', $future->send(new Request('GET', '/'))->getContent());
    }

    public function testADocumentRootWithASeparatorAtItsEnd(): void
    {
        $this->createTestFile('index', '<?php echo $_SERVER["DOCUMENT_ROOT"];');

        $response = (new Client($this->testDocumentRoot . '//'))->send(new Request('GET', '/'));

        $this->assertSame($this->testDocumentRoot, $response->getContent());
    }

    #[TestWith(['/sub/..'])]
    #[TestWith(['/./'])]
    public function testADocumentRootWithDots(string $end): void
    {
        $this->createDirectory('sub');
        $this->createTestFile('index', '<?php echo $_SERVER["DOCUMENT_ROOT"];');

        $response = (new Client($this->testDocumentRoot . $end))->send(new Request('GET', '/'));

        $this->assertSame(realpath($this->testDocumentRoot), $response->getContent());
    }

    public function testTheRootOfTheFilesystem(): void
    {
        $file = (string) realpath($this->createTestFile('page', '<?php echo json_encode([$_SERVER["DOCUMENT_ROOT"], $_SERVER["SCRIPT_FILENAME"]]);'));
        $root = DIRECTORY_SEPARATOR === '\\' ? substr($file, 0, 3) : '/';
        $path = str_replace('\\', '/', substr($file, strlen($root)));

        $response = (new Client($root))->send(new Request('GET', '/' . implode('/', array_map(rawurlencode(...), explode('/', $path)))));

        $this->assertSame([$root, rtrim($root, '\\/') . '/' . $path], json_decode($response->getContent(), true));
    }

    private function createClient(?string $frontController = 'index.php', ?StaticFiles $staticFiles = null, BuiltInServer $server = new BuiltInServer()): Client
    {
        return new Client($this->testDocumentRoot, $frontController, $staticFiles, server: $server);
    }

    /**
     * @return array{Response, list<mixed>} The response, and what the callbacks got
     */
    private function startWithoutPhp(Client $client, Request $request): array
    {
        $calls = [];
        $pending = $client->start($request, new TransferOptions(
            onHeaders: static function (int $statusCode, array $headers) use (&$calls): void {
                $calls[] = [$statusCode, $headers];
            },
            onBody: static function (string $part) use (&$calls): void {
                $calls[] = $part;
            },
        ));

        $this->assertInstanceOf(PendingResponse::class, $pending);
        $this->assertTrue($pending->isTerminated());

        return [$pending->getResponse(), $calls];
    }
}
