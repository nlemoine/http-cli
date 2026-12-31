<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\Process\TemporaryDirectory;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * What the servers that start PHP do too: with its settings, its files, its sessions and its end.
 */
abstract class AbstractProcessServerContractTestCase extends AbstractServerContractTestCase
{
    /**
     * Variable that makes PHP start more processes
     */
    protected const string WORKERS = '';

    /**
     * @param list<string> $phpOptions
     * @param array<string, string|false> $env
     */
    abstract protected function createServer(array $phpOptions = [], array $env = []): ServerInterface;

    public function testNothingIsLeftAfterTheResponse(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' echo "ok";');
        $server = $this->createServer();

        $this->assertSame('ok', $this->send($server, new Request('GET', '/'))->getContent());
        $this->assertNothingIsLeft();
    }

    public function testStopsAScriptThatReachesTheTimeout(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' file_put_contents("php://stderr", "started\n"); sleep(30);');

        $connection = $this->sendUntilTheScriptRuns($this->createServer(), $this->createUpload(), session: []);

        $this->assertNothingIsLeft();
        $this->assertSame("started\n", $this->assertTimeout($connection, isIdle: false)->getErrorOutput());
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
        // The exit code of a process that SIGKILL ends
        $this->assertSame("last words\nPHP ended before it sent a response, with the exit code 137.\n", $connection->getErrorOutput());
        $this->assertSame([
            'a' => 1,
        ], $connection->getSession());
        $this->assertSame([[500, []]], $calls);
    }

    /**
     * Nobody else can know the exit code then.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAnswersForAServerWhoseEndIsReadByTheCaller(): void
    {
        $this->createTestFile('index', '<?php posix_kill(getmypid(), 9);');

        $output = $this->runCaller(<<<'PHP'
            pcntl_async_signals(true);
            pcntl_signal(SIGCHLD, static function (): void {
                while (pcntl_waitpid(-1, $status, WNOHANG) > 0);
            });
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getStatusCode(), ' ', $connection->getErrorOutput();
            PHP)->getOutput();

        $this->assertSame("500 PHP ended before it sent a response.\n", $output);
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
     * It starts nothing to know it: PHP needs a directory first.
     */
    public function testIsAvailable(): void
    {
        $output = $this->runCaller('echo json_encode($server->isAvailable());', phpOptions: ['-d', 'disable_functions=mkdir'])->getOutput();

        $this->assertSame('true', $output);
    }

    /**
     * @param string $executable In the temporary directory of the test, when it starts with a slash
     */
    #[TestWith(['/no-php', false])]
    #[TestWith(['/file', false])]
    #[TestWith(['/public', false])]
    #[TestWith(['/program', true])]
    #[TestWith(['no-php-has-this-name', false])]
    #[TestWith(['../program', true])]
    public function testIsAvailableWithTheGivenExecutable(string $executable, bool $isAvailable): void
    {
        touch($this->tempDir . '/file');
        $this->createProgram('program');
        $server = new ($this->createServer()::class)($executable[0] === '/' ? $this->tempDir . $executable : $executable);

        $this->assertSame($isAvailable, $server->isAvailable());

        if (! $isAvailable) {
            $this->expectException(ConnectException::class);
            $this->expectExceptionMessage($executable . '" can not be run');
        }

        $server->checkAvailability();
    }

    public function testIsAvailableWithTheNameOfAProgram(): void
    {
        $class = $this->createServer()::class;
        $file = self::getExecutable($class);

        $output = $this->runCallerWith($class, [basename($file)], 'echo json_encode($server->isAvailable());', [
            'PATH' => dirname($file),
        ])->getOutput();

        $this->assertSame('true', $output);
    }

    /**
     * It is the one that PHP is looked for with, whatever the one of the current process has.
     */
    public function testIsAvailableWithTheNameOfAProgramOfTheGivenPath(): void
    {
        $this->createProgram('n5s-program');
        $class = $this->createServer()::class;

        $this->assertTrue((new $class('n5s-program', [], [
            'PATH' => $this->testDocumentRoot . PATH_SEPARATOR . $this->tempDir,
        ]))->isAvailable());
        $this->assertFalse((new $class('n5s-program', [], [
            'PATH' => $this->testDocumentRoot,
        ]))->isAvailable());

        $output = $this->runCallerWith($class, ['n5s-program', [], [
            'PATH' => $this->testDocumentRoot,
        ]], 'echo json_encode($server->isAvailable());', [
            'PATH' => $this->tempDir,
        ])->getOutput();
        $this->assertSame('false', $output);
    }

    /**
     * An application can turn the warnings into exceptions.
     */
    public function testIsNotAvailableWhenTheTemporaryDirectoryIsHidden(): void
    {
        $output = $this->runCaller(<<<'PHP'
            set_error_handler(static function (int $level, string $message): bool {
                if ((error_reporting() & $level) !== 0) {
                    throw new ErrorException($message);
                }

                return true;
            });
            echo json_encode($server->isAvailable());
            PHP
            , phpOptions: ['-d', 'error_reporting=-1', '-d', 'open_basedir=' . dirname(__DIR__, 2)])->getOutput();

        $this->assertSame('false', $output);
    }

    /**
     * As when open_basedir hides the one of the system.
     */
    #[TestWith(['missing'])]
    #[TestWith(['file'])]
    public function testIsNotAvailableWithoutATemporaryDirectory(string $name): void
    {
        touch($this->tempDir . '/file');
        $directory = realpath($this->tempDir) . DIRECTORY_SEPARATOR . $name;

        $output = $this->runCaller('try { $server->checkAvailability(); } catch (n5s\HttpCli\Exception\ConnectException $e) { echo $e->getMessage(); }', phpOptions: ['-d', 'sys_temp_dir="' . addcslashes($directory, '"\\$') . '"'])->getOutput();

        $this->assertSame('The temporary directory "' . $directory . '" can not be written.', $output);
    }

    /**
     * Many hosts disable the first one, and some of them the others.
     */
    #[TestWith(['proc_open'])]
    #[TestWith(['proc_get_status'])]
    #[TestWith(['proc_close'])]
    #[TestWith(['proc_terminate'])]
    #[TestWith(['restore_error_handler'])]
    #[TestWith(['set_error_handler'])]
    #[TestWith(['stream_select'])]
    #[TestWith(['stream_socket_client'])]
    #[TestWith(['usleep'])]
    public function testIsNotAvailableWithoutAFunctionItNeeds(string $function): void
    {
        $this->createTestFile('index', '');

        $output = $this->runCaller(<<<'PHP'
            echo json_encode($server->isAvailable());
            foreach ([$server->checkAvailability(...), static fn () => $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), [])] as $function) {
                try {
                    $function();
                } catch (n5s\HttpCli\Exception\ConnectException $e) {
                    echo "\n", $e->getMessage();
                }
            }
            PHP
            , phpOptions: ['-d', 'disable_functions=' . $function])->getOutput();

        $message = 'The server needs the function ' . $function . '(), which is disabled.';
        $this->assertSame("false\n" . $message . "\n" . $message, $output);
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

    /**
     * A file that the system can run, in the temporary directory of the test.
     */
    private function createProgram(string $name): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            // The name is enough to run it there too
            copy(PHP_BINARY, $this->tempDir . '/' . $name . '.exe');

            return;
        }

        file_put_contents($this->tempDir . '/' . $name, "#!/bin/sh\n");
        chmod($this->tempDir . '/' . $name, 0755);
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
