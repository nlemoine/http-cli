<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection;
use n5s\HttpCli\Server\ServerInterface;
use n5s\HttpCli\Server\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * What both servers do, where each one has its own way to do it.
 */
abstract class AbstractServerContractTestCase extends AbstractServerTestCase
{
    protected const string PHP_SAPI = '';

    /**
     * Variable that makes PHP start more processes
     */
    protected const string WORKERS = '';

    /**
     * @param list<string> $phpOptions
     * @param array<string, string|false> $env
     */
    abstract protected function createServer(array $phpOptions = [], array $env = []): ServerInterface;

    public function testRunsTheScript(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            http_response_code(201);
            header('X-A: 1');
            header('X-A: 2', false);
            header_remove('X-Powered-By');
            header('Content-Type: application/json');
            echo json_encode([$_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['SERVER_NAME'], $_GET, $_POST, $_COOKIE, file_get_contents('php://input'), PHP_SAPI, getcwd() === __DIR__]);
            PHP);

        $connection = $this->send($this->createServer(), new Request(
            'POST',
            'http://example.com/a%20b?c[]=d',
            [['Content-Type', 'application/x-www-form-urlencoded'], ['Cookie', 'e=f%20g']],
            'h[i]=j'
        ));

        $this->assertSame(201, $connection->getStatusCode());
        $this->assertSame('Created', $connection->getReasonPhrase());
        $this->assertSame(['X-A: 1', 'X-A: 2', 'Content-Type: application/json'], $connection->getHeaders());
        $this->assertNull($connection->getSession());
        $this->assertSame('', $connection->getErrorOutput());
        $this->assertSame([
            'POST', '/a%20b?c[]=d', 'example.com',
            [
                'c' => ['d'],
            ],
            [
                'h' => [
                    'i' => 'j',
                ],
            ],
            [
                'e' => 'f g',
            ],
            'h[i]=j', static::PHP_SAPI, true,
        ], json_decode($connection->getContent(), true));
    }

    public function testTheScriptGetsAMethodThatTheServerDoesNotKnow(): void
    {
        $this->createTestFile('index', '<?php echo $_SERVER["REQUEST_METHOD"], " ", file_get_contents("php://input"), " ", isset($_SERVER["CONTENT_LENGTH"]) ? "length" : "no length";');
        $server = $this->createServer();

        $this->assertSame('PURGE abc length', $this->send($server, new Request('PURGE', '/', [], 'abc'))->getContent());
        $this->assertSame('get  no length', $this->send($server, new Request('get', '/'))->getContent());
    }

    public function testNothingIsLeftAfterTheResponse(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' echo "ok";');
        $server = $this->createServer();

        $this->assertSame('ok', $this->send($server, new Request('GET', '/'))->getContent());
        $this->assertNothingIsLeft();
    }

    public function testRequestsRunAtTheSameTime(): void
    {
        // Each script waits for the two others
        $this->createTestFile('index', <<<'PHP'
            <?php
            $directory = dirname(__DIR__) . '/started';
            touch($directory . '/' . $_GET['n']);
            for ($i = 0; $i < 2000 && count(scandir($directory)) < 5; $i++) {
                usleep(5000);
            }
            echo $_GET['n'], count(scandir($directory)) - 2;
            PHP);
        mkdir($this->tempDir . '/started');
        $server = $this->createServer();
        $connections = array_map(fn (int $n): Connection => $this->start($server, new Request('GET', '/?n=' . $n), maxHostConnections: 3), [1, 2, 3]);

        $this->wait($server, ...$connections);

        $this->assertSame(['13', '23', '33'], array_map(static fn (Connection $connection): string => $connection->getContent(), $connections));
    }

    public function testGivesTheResponseWhileTheScriptRuns(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            header('X-A: 1');
            foreach (['a', 'b'] as $part) {
                echo str_repeat($part, 5000);
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
                for ($i = 0; $i < 2000 && ! file_exists(dirname(__DIR__) . '/' . $part); $i++) {
                    usleep(5000);
                }
                echo file_exists(dirname(__DIR__) . '/' . $part) ? 'received ' : 'not received ';
            }
            PHP);
        $received = '';
        $options = new TransferOptions(
            onHeaders: static function (int $statusCode, array $headers) use (&$received): void {
                $received .= $statusCode . (in_array('X-A: 1', $headers, true) ? ' with headers ' : ' without headers ');
            },
            onBody: function (string $data) use (&$received): void {
                $received .= str_replace([str_repeat('a', 5000), str_repeat('b', 5000)], ['A ', 'B '], $data);
                foreach (['a', 'b'] as $part) {
                    if (str_contains($received, strtoupper($part) . ' ')) {
                        touch($this->tempDir . '/' . $part);
                    }
                }
            },
        );

        $connection = $this->send($this->createServer(), new Request('GET', '/'), $options);

        $this->assertSame('200 with headers A received B received ', $received);
        $this->assertSame(200, $connection->getStatusCode());
        $this->assertSame('', $connection->getContent());
    }

    public function testStopsAScriptThatReachesTheTimeout(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' file_put_contents("php://stderr", "started\n"); sleep(30);');

        $connection = $this->sendUntilTheScriptRuns($this->createServer(), $this->createUpload(), session: []);

        $this->assertNothingIsLeft();
        $this->assertSame("started\n", $connection->getErrorOutput());
        $this->assertTimeout($connection, isIdle: false);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testStopsAScriptThatIgnoresTheSignal(): void
    {
        $this->createTestFile('index', '<?php pcntl_signal(SIGTERM, SIG_IGN); ' . self::REMEMBER . ' for ($i = 0; $i < 600; $i++) { usleep(50000); }');

        // The php.ini of php-cgi can disable the functions of pcntl, even if the one of php doesn't
        $connection = $this->sendUntilTheScriptRuns($this->createServer(['-d', 'disable_functions=']), new Request('GET', '/'));

        $this->assertNothingIsLeft();
        $this->assertTimeout($connection, isIdle: false);
    }

    public function testGivesUpARequest(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(30);');
        $server = $this->createServer();
        $connection = $this->start($server, $this->createUpload(), new TransferOptions(session: []));
        while (! is_file($this->tempDir . '/directory') && ! $connection->isClosed()) {
            $server->select(0.1);
        }

        $server->stop($connection);

        $this->assertTrue($connection->isClosed());
        $this->assertNothingIsLeft();
        $server->stop($connection);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The request was canceled.');
        $connection->getContent();
    }

    /**
     * The response of the first request goes on arriving meanwhile.
     */
    public function testACallbackThatSendsAnotherRequestGetsTheBodyInItsOrder(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            if (isset($_GET['other'])) {
                usleep(300000);
                exit('other');
            }
            foreach (range('A', 'H') as $letter) {
                echo str_repeat($letter, 50000);
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
            }
            PHP);
        $server = $this->createServer();
        $contents = [];

        $connection = $this->send($server, new Request('GET', '/'), new TransferOptions(onHeaders: function () use ($server, &$contents): void {
            $contents[] = $this->send($server, new Request('GET', '/?other'))->getContent();
        }));

        $this->assertSame(['other'], $contents);
        $this->assertSame(
            implode('', array_map(static fn (string $letter): string => str_repeat($letter, 50000), range('A', 'H'))),
            $connection->getContent()
        );
    }

    /**
     * PHP has ended long before everything is read.
     */
    public function testASlowCallbackLosesNothing(): void
    {
        $this->createTestFile('index', '<?php echo str_repeat("a", 300000);');
        $lengths = [];

        $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(onBody: static function (string $data) use (&$lengths): void {
            $lengths[] = strlen($data);
            usleep(150_000);
        }));

        $this->assertSame(300000, array_sum($lengths));
        $this->assertGreaterThan(1, count($lengths));
    }

    /**
     * The server has sent its response, and may have ended, when the caller comes back.
     */
    #[TestWith([60.0, null])]
    #[TestWith([60.0, 0.3])]
    #[TestWith([0.6, null])]
    // The server doesn't end by itself then
    #[TestWith([0.6, null, 'posix_kill'])]
    public function testGivesTheResponseToACallerThatWasBusy(float $timeout, ?float $idleTimeout, string $disabledFunction = ''): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $server = $this->createServer(['-d', 'disable_functions=' . $disabledFunction]);

        // PHP may not have the time to start on a busy machine: everything is then longer
        for ($factor = 1; ; $factor *= 2) {
            $connection = $this->start($server, new Request('GET', '/'), new TransferOptions($factor * $timeout, $idleTimeout));

            while (! $connection->isClosed() && ($connection->getSocket() === null || $connection->isSending())) {
                $server->select(0.01);
            }

            if (! $connection->isClosed() || $factor === 16) {
                break;
            }
        }

        usleep($factor * 700_000);
        $this->wait($server, $connection);

        $this->assertSame('ok', $connection->getContent());
    }

    /**
     * A web server answers with an error of its own.
     */
    #[RequiresPhpExtension('posix')]
    public function testAnswersForAServerThatDiesWithoutAResponse(): void
    {
        $this->createTestFile('index', '<?php session_start(); $_SESSION["a"] = 2; header("X-A: 1"); echo "a"; file_put_contents("php://stderr", "last words"); posix_kill(getmypid(), 9);');
        $calls = [];

        $connection = $this->send($this->createServer(['-d', 'output_buffering=4096']), new Request('GET', '/'), new TransferOptions(
            session: [
                'a' => 1,
            ],
            onHeaders: static function (int $statusCode, array $headers) use (&$calls): void {
                $calls[] = [$statusCode, $headers];
            },
        ));

        $this->assertSame(500, $connection->getStatusCode());
        $this->assertSame('Internal Server Error', $connection->getReasonPhrase());
        $this->assertSame([], $connection->getHeaders());
        $this->assertSame('', $connection->getContent());
        $this->assertSame('last words', $connection->getErrorOutput());
        $this->assertSame([
            'a' => 1,
        ], $connection->getSession());
        $this->assertSame([[500, []]], $calls);
    }

    #[RequiresPhpExtension('posix')]
    #[TestWith([''])]
    #[TestWith(['header("Content-Length: 5000");'])]
    public function testRefusesAResponseThatAServerDidNotFinish(string $code): void
    {
        $this->createTestFile('index', '<?php ' . $code . ' echo str_repeat("a", 5000); while (ob_get_level() > 0) { ob_end_flush(); } flush(); posix_kill(getmypid(), 9);');

        $connection = $this->send($this->createServer(), new Request('GET', '/'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('PHP ended in the middle of the response.');
        $connection->getStatusCode();
    }

    public function testRefusesABodyShorterThanItsLength(): void
    {
        $this->createTestFile('index', '<?php header("Content-Length: 4"); echo "abc";');

        $connection = $this->send($this->createServer(), new Request('GET', '/'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The response ended 1 bytes before the length it announced.');
        $connection->getContent();
    }

    #[DataProvider('provideFatalErrors')]
    public function testAFatalErrorGivesAnErrorWithoutItsMessage(string $code, string $message): void
    {
        $this->createTestFile('index', '<?php ' . $code);

        $connection = $this->send($this->createServer(['-d', 'log_errors=1', '-d', 'error_log=', '-d', 'memory_limit=32M']), new Request('GET', '/'), new TransferOptions(session: []));

        $this->assertSame(500, $connection->getStatusCode());
        $this->assertSame('', $connection->getContent());
        $this->assertStringContainsString($message, $connection->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFatalErrors(): iterable
    {
        yield 'unknown function' => ['unknown_function();', 'unknown_function'];
        yield 'exhausted memory' => ['str_repeat("a", 1 << 28);', 'Allowed memory size'];
        yield 'parse error' => ['a b;', 'syntax error'];
    }

    public function testDoesNotBlockOnALargeOutput(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            for ($i = 0; $i < 32; $i++) {
                echo str_repeat(chr(65 + $i), 131072);
                file_put_contents('php://stderr', str_repeat(chr(65 + $i), 65535) . "\n");
            }
            PHP);

        $connection = $this->send($this->createServer(), new Request('GET', '/'));

        $this->assertSame(32 * 131072, strlen($connection->getContent()));
        $this->assertSame(range(chr(65), chr(96)), array_map(static fn (string $part): string => $part[0], str_split($connection->getContent(), 131072)));
        // Only the end is kept, with the last line of php -S, which is removed
        $this->assertLessThanOrEqual(1048576, strlen($connection->getErrorOutput()));
        $this->assertGreaterThan(1048000, strlen($connection->getErrorOutput()));
        $this->assertStringEndsWith(str_repeat(chr(96), 65535) . "\n", $connection->getErrorOutput());
    }

    public function testSendsAStreamWithoutLoadingIt(): void
    {
        $this->createTestFile('index', '<?php $input = fopen("php://input", "r"); $hash = hash_init("md5"); hash_update_stream($hash, $input); echo hash_final($hash);');
        $file = $this->tempDir . '/body';
        $handle = fopen($file, 'w+');
        $this->assertIsResource($handle);
        for ($i = 0; $i < 20; $i++) {
            fwrite($handle, str_repeat(chr(65 + $i), 1024 * 1024));
        }
        rewind($handle);
        $server = $this->createServer(['-d', 'post_max_size=0']);
        $this->send($server, new Request('GET', '/'));
        memory_reset_peak_usage();
        $memory = memory_get_usage();

        $content = $this->send($server, new Request('PUT', '/', [['Content-Type', 'application/octet-stream']], $handle))->getContent();

        $this->assertSame(md5_file($file), $content);
        $this->assertLessThan(5 * 1024 * 1024, memory_get_peak_usage() - $memory);
    }

    public function testKeepsTheUploadsForItself(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            $file = $_FILES['file'];
            echo json_encode([$file['name'], $file['error'], is_uploaded_file($file['tmp_name']), realpath(dirname($file['tmp_name'])) === realpath(ini_get('upload_tmp_dir')), file_get_contents($file['tmp_name'])]);
            // PHP doesn't remove it if it is no longer where it was
            rename($file['tmp_name'], $file['tmp_name'] . '-kept');
            PHP . self::REMEMBER);

        $connection = $this->send($this->createServer(), $this->createUpload());

        $this->assertSame(['a.txt', 0, true, true, 'contents'], json_decode($connection->getContent(), true));
        $this->assertNothingIsLeft();
    }

    public function testRunsTheScriptsOfSeveralDocumentRoots(): void
    {
        $server = $this->createServer();
        $connections = [];

        foreach (['a', 'b'] as $name) {
            $documentRoot = $this->createDirectory($name);
            $file = $this->createTestFile($name . '/index', '<?php echo basename(getcwd()), basename($_SERVER["DOCUMENT_ROOT"]);');
            $connections[] = $server->start(new Request('GET', '/'), new Script((string) realpath($file), '/index.php'), $documentRoot, [
                'DOCUMENT_ROOT' => $documentRoot,
            ]);
        }

        $this->wait($server, ...$connections);

        $this->assertSame(['aa', 'bb'], array_map(static fn (Connection $connection): string => $connection->getContent(), $connections));
    }

    public function testPhpKeepsTheSessionForTheNextRequests(): void
    {
        $this->createTestFile('index', '<?php session_name("NAME"); session_start(); echo $_SESSION["count"] = ($_SESSION["count"] ?? 0) + 1;');
        $server = $this->createServer();

        $first = $this->send($server, new Request('GET', '/'));
        $this->assertSame('1', $first->getContent());
        $this->assertSame(1, preg_match('/^Set-Cookie: (NAME=[^;]+); path=\/(;|$)/m', implode("\n", $first->getHeaders()), $matches));

        $this->assertSame('2', $this->send($server, new Request('GET', '/', [['Cookie', $matches[1]]]))->getContent());
        $this->assertSame('1', $this->send($server, new Request('GET', '/'))->getContent());
        $this->assertSame('1', $this->send($this->createServer(), new Request('GET', '/', [['Cookie', $matches[1]]]))->getContent());
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideSessions')]
    public function testAGivenSession(array $session, string $code, array $expected, string $content): void
    {
        $this->createTestFile('index', '<?php ini_set("display_errors", "1"); ' . $code);

        $connection = $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(session: $session));

        $this->assertSame($content, $connection->getContent());
        $this->assertSame($expected, $connection->getSession());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, mixed>, string}>
     */
    public static function provideSessions(): iterable
    {
        yield 'changed' => [[
            'a' => 1,
        ], 'session_start(); echo $_SESSION["a"]++;', [
            'a' => 2,
        ], '1'];
        yield 'not before the script starts it' => [[
            'a' => 1,
        ], 'var_dump(isset($_SESSION));', [
            'a' => 1,
        ], "bool(false)\n"];
        yield 'closed before the end' => [[], 'session_start(); $_SESSION["a"] = 1; session_write_close(); $_SESSION["a"] = 2;', [
            'a' => 1,
        ], ''];
        yield 'destroyed' => [[
            'a' => 1,
        ], 'session_start(); session_destroy();', [], ''];
        // PHP writes the session once all of this has run
        yield 'changed by a shutdown function and a destructor' => [[], <<<'PHP'
            session_start();
            register_shutdown_function(static function () { $_SESSION['function'] = true; });
            $object = new class() {
                public function __destruct()
                {
                    $_SESSION['destructor'] = true;
                }
            };
            PHP
            , [
                'function' => true,
                'destructor' => true,
            ], ''];
        yield 'before an error' => [[], 'session_start(); $_SESSION["a"] = 1; ini_set("display_errors", "0"); unknown_function();', [
            'a' => 1,
        ], ''];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('sessionHeadersProvider')]
    public function testTheHeadersOfAGivenSession(string $code, array $expected, ?string $cookie = null): void
    {
        $this->createTestFile('index', '<?php session_cache_limiter(""); ' . $code);
        $server = $this->createServer([
            '-d', 'expose_php=0',
            // The default values before PHP 8.6
            '-d', 'session.cookie_httponly=0',
            '-d', 'session.cookie_samesite=',
            '-d', 'session.use_strict_mode=0',
        ]);

        $connection = $this->send($server, new Request('GET', '/', $cookie === null ? [] : [['Cookie', $cookie]]), new TransferOptions(session: []));

        $this->assertSame([...$expected, 'Content-type: text/html; charset=UTF-8'], preg_replace('/[0-9a-f]{32}/', 'random', $connection->getHeaders()));
    }

    /**
     * What php-cgi sends for the same scripts.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2?: string}>
     */
    public static function sessionHeadersProvider(): iterable
    {
        $received = 'PHPSESSID=received';

        yield 'new ID' => ['session_start();', ['Set-Cookie: PHPSESSID=random; path=/']];
        yield 'ID of the request' => ['session_start();', [], $received];
        yield 'ID chosen instead of the one of the request' => ['session_id("chosen"); session_start();', ['Set-Cookie: PHPSESSID=chosen; path=/'], $received];
        // PHP refuses these characters when it keeps the sessions in its files
        yield 'ID with special characters' => ['session_id("a;b=c/d~"); session_start();', ['Set-Cookie: PHPSESSID=a%3Bb%3Dc%2Fd%7E; path=/']];
        yield 'session started again' => ['session_start(); session_write_close(); session_start();', ['Set-Cookie: PHPSESSID=received; path=/'], $received];
        yield 'regenerated ID' => ['session_start(); session_regenerate_id();', ['Set-Cookie: PHPSESSID=random; path=/'], $received];
        yield 'regenerated ID in strict mode' => ['session_start(["use_strict_mode" => "1"]); session_regenerate_id(true);', ['Set-Cookie: PHPSESSID=random; path=/'], $received];
        yield 'handler of the script' => [
            'session_set_save_handler(new class() extends SessionHandler { public function create_sid(): string { return "own"; } }, true); session_start();',
            ['Set-Cookie: PHPSESSID=own; path=/'],
        ];
    }

    public function testASessionThatTheScriptDoesNotUseIsGivenBackAsItIs(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $request = new Request('GET', '/');

        $session = $this->send($this->createServer(), $request, new TransferOptions(session: [
            'request' => $request,
        ]))->getSession();

        $this->assertSame([
            'request' => $request,
        ], $session);
    }

    public function testASessionThatPhpStartsItself(): void
    {
        $this->createTestFile('index', '<?php var_dump(session_status() === PHP_SESSION_ACTIVE); echo $_SESSION["a"]++, count(preg_grep("/^Set-Cookie: /i", headers_list()));');

        $connection = $this->send(
            $this->createServer(['-d', 'session.auto_start=1', '-d', 'display_errors=1', '-d', 'error_reporting=-1']),
            new Request('GET', '/'),
            new TransferOptions(session: [
                'a' => 1,
            ])
        );

        $this->assertSame("bool(true)\n11", $connection->getContent());
        $this->assertSame([
            'a' => 2,
        ], $connection->getSession());
    }

    /**
     * Symfony does it: the module of PHP keeps the session in the files of the server then.
     */
    public function testTheSessionHandlerOfTheScriptWins(): void
    {
        $this->createTestFile('index', '<?php session_set_save_handler(new SessionHandler(), false); session_start(); $_SESSION["n"] = ($_SESSION["n"] ?? 0) + 1; echo $_SESSION["n"], " ", session_id();');
        $server = $this->createServer();
        $options = new TransferOptions(session: [
            'n' => 41,
        ]);

        $first = $this->send($server, new Request('GET', '/'), $options);
        [$n, $id] = explode(' ', $first->getContent());
        $second = $this->send($server, new Request('GET', '/', [['Cookie', 'PHPSESSID=' . $id]]), $options);

        $this->assertSame(['1', '2 ' . $id], [$n, $second->getContent()]);
        $this->assertSame([
            'n' => 41,
        ], $second->getSession());
    }

    public function testThePhpOptionsWin(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([ini_get("display_errors"), ini_get("log_errors"), ini_get("opcache.enable"), ini_get("memory_limit"), $_SERVER["argv"] ?? null]);');

        $content = $this->send($this->createServer(['-d', 'memory_limit=99M', '-d', 'register_argc_argv=0']), new Request('GET', '/'))->getContent();
        $this->assertContains($content, ['["0","1","0","99M",null]', '["0","1",false,"99M",null]']);

        $content = $this->send($this->createServer(['-d', 'display_errors=1', '-d', 'log_errors=0', '-d', 'opcache.enable=1', '-d', 'register_argc_argv=0']), new Request('GET', '/'))->getContent();
        $this->assertMatchesRegularExpression('/^\["1","0",(?:"1"|false),/', $content);
    }

    /**
     * As in the Docker images of PHP, where it displays the errors and doesn't log them.
     */
    public function testGivesTheMessageOfAFatalErrorWithoutPhpIni(): void
    {
        $this->createTestFile('index', '<?php unknown_function();');

        $connection = $this->send($this->createServer(['-n']), new Request('GET', '/'));

        $this->assertSame([500, ''], [$connection->getStatusCode(), $connection->getContent()]);
        $this->assertStringContainsString('Call to undefined function unknown_function()', $connection->getErrorOutput());
    }

    public function testTheEnvironment(): void
    {
        $this->createTestFile('index', '<?php echo json_encode(array_map(getenv(...), ["TEST_INHERITED", "TEST_ADDED", "TEST_REMOVED", "' . static::WORKERS . '"]));');
        $variables = ['TEST_INHERITED=a', 'TEST_ADDED=b', 'TEST_REMOVED=c', static::WORKERS . '=4'];
        $server = $_SERVER;
        foreach ($variables as $variable) {
            putenv($variable);
            // Process only gives the variables that PHP found when it started
            [$name, $_SERVER[$name]] = explode('=', $variable);
        }

        try {
            $connection = $this->send($this->createServer([], [
                'TEST_ADDED' => 'added',
                'TEST_REMOVED' => false,
                static::WORKERS => '2',
            ]), new Request('GET', '/'));
        } finally {
            foreach ($variables as $variable) {
                putenv(explode('=', $variable)[0]);
            }
            $_SERVER = $server;
        }

        $this->assertSame('["a","added",false,false]', $connection->getContent());
    }

    public function testFailsWithoutAPhpBinary(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $server = new ($this->createServer()::class)($this->tempDir . '/no-php');

        $this->expectException(TransportException::class);
        $this->send($server, new Request('GET', '/'))->getContent();
    }

    /**
     * Neither a shell nor PHP reads something else in it than a path.
     */
    #[TestWith(['-r phpinfo();'])]
    #[TestWith(['a b $(touch injected) `touch injected` & touch injected; \'"%PATH%!é'])]
    public function testTheDocumentRootIsOnlyAPath(string $name): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $name = str_replace('"', '', $name);
        }
        $documentRoot = $this->tempDir . '/' . $name;
        mkdir($documentRoot);
        file_put_contents($documentRoot . '/index.php', '<?php echo getcwd() === __DIR__ && $_SERVER["DOCUMENT_ROOT"] === $_GET["root"] ? "ok" : getcwd();');
        $request = new Request('GET', '/?root=' . rawurlencode($documentRoot));
        $server = $this->createServer();

        $connection = $server->start($request, new Script((string) realpath($documentRoot . '/index.php'), '/index.php'), $documentRoot, [
            'DOCUMENT_ROOT' => $documentRoot,
        ]);
        $this->wait($server, $connection);

        $this->assertSame('ok', $connection->getContent());
        $this->assertSame(['index.php'], array_values(array_diff(scandir($documentRoot) ?: [], ['.', '..'])));
    }

    /**
     * Its destructors don't run after a fatal error.
     */
    #[TestWith(['ini_set("display_errors", "0"); ini_set("memory_limit", "20M"); str_repeat("a", 1 << 28);'])]
    #[TestWith(['exit;'])]
    #[TestWith(['throw new Exception();'])]
    public function testNothingIsLeftWhenTheCallerEnds(string $code): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(30);');

        $this->runCaller(
            <<<'PHP'
            $GLOBALS['connection'] = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), [], new n5s\HttpCli\Request\TransferOptions(session: []));
            $GLOBALS['server'] = $server;
            while (! is_file(dirname($script->realPath, 2) . '/directory') && ! $GLOBALS['connection']->isClosed()) {
                $server->select(0.1);
            }
            PHP . $code
        );

        $this->assertNothingIsLeft();
        $this->assertDirectoryDoesNotExist(dirname((string) file_get_contents($this->tempDir . '/directory')));
    }

    /**
     * No code of the caller runs then.
     */
    #[RequiresPhpExtension('posix')]
    public function testNoProcessIsLeftWhenTheCallerIsKilled(): void
    {
        $this->createTestFile('index', '<?php file_put_contents(dirname(__DIR__) . "/directory", dirname(ini_get("upload_tmp_dir"), 1)); touch(dirname(__DIR__) . "/pid-" . getmypid()); sleep(30);');

        // Each process could keep the others alive with what it inherits
        $this->runCaller(<<<'PHP'
            for ($i = 0; $i < 3; $i++) {
                $connections[] = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            }
            for ($end = microtime(true) + 20; count(glob(dirname($script->realPath, 2) . '/pid-*')) < 3 && microtime(true) < $end;) {
                $server->select(0.1);
            }
            posix_kill(getmypid(), 9);
            PHP);

        // It can't be removed then, only the process of the caller could do it
        $directory = (string) file_get_contents($this->tempDir . '/directory');
        $this->assertStringContainsString('/n5s-http-cli-', $directory);
        (new TemporaryDirectory($directory))->remove();
        $ids = array_map(static fn (string $file): string => substr(basename($file), 4), glob($this->tempDir . '/pid-*') ?: []);
        $this->assertCount(3, $ids);

        for ($end = microtime(true) + 5; ($output = shell_exec('ps -o pid= -p ' . implode(',', $ids))) !== null && microtime(true) < $end;) {
            usleep(10_000);
        }

        $this->assertNull($output);
    }

    /**
     * The copy keeps the standard input of the shell that watches PHP open.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopsAScriptWhenTheCallerHasACopy(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(30);');

        $output = $this->runCaller(<<<'PHP'
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            while (! is_file(dirname($script->realPath, 2) . '/directory') && ! $connection->isClosed()) {
                $server->select(0.1);
            }
            $id = pcntl_fork();
            if ($id === 0) {
                sleep(30);
                exit;
            }
            $server->stop($connection);
            echo posix_kill((int) file_get_contents(dirname($script->realPath, 2) . '/pid'), 0) ? 'running' : 'stopped';
            posix_kill($id, 9);
            pcntl_waitpid($id, $status);
            PHP)->getOutput();

        $this->assertSame('stopped', $output);
        $this->assertNothingIsLeft();
    }

    public function testDoesNotWaitForTheProgramsThatTheScriptLeaves(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A shell of Windows does not leave a program this way');
        }

        $this->createTestFile('index', '<?php exec("sleep 5 > /dev/null 2>&1 &"); echo "ok";');
        $start = microtime(true);

        $this->assertSame('ok', $this->send($this->createServer(), new Request('GET', '/'))->getContent());
        $this->assertLessThan(4, microtime(true) - $start);
    }

    /**
     * Run code that uses the server in a process of its own.
     *
     * @param array<string, string> $environment
     * @param list<string> $phpOptions
     * @param array<string, string> $env The one that is given to the server
     */
    protected function runCaller(string $code, array $environment = [], array $phpOptions = [], array $env = []): Process
    {
        return $this->runCallerOf($this->createServer()::class, $code, $environment, $phpOptions, $env);
    }

    /**
     * Send a request that reaches its timeout, with more time when PHP had not enough to start on a busy machine.
     *
     * @param array<mixed>|null $session
     */
    protected function sendUntilTheScriptRuns(ServerInterface $server, Request $request, ?array $session = null): Connection
    {
        for ($timeout = 1.5; ; $timeout *= 2) {
            $start = microtime(true);
            $connection = $this->send($server, $request, new TransferOptions(timeout: $timeout, session: $session));
            $this->assertLessThan($timeout + 5, microtime(true) - $start);

            if (is_file($this->tempDir . '/directory') || $timeout > 10) {
                return $connection;
            }
        }
    }
}
