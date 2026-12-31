<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use InvalidArgumentException;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\PhpCgiServer;
use n5s\HttpCli\Server\Process\TemporaryDirectory;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * What a script sees and sends is compared with a web server in the two conformance tests.
 */
final class PhpCgiServerTest extends AbstractProcessServerContractTestCase
{
    protected const string PHP_SAPI = 'cgi-fcgi';

    protected const string WORKERS = 'PHP_FCGI_CHILDREN';

    #[RequiresOperatingSystemFamily('Windows')]
    public function testDoesNotWorkOnWindows(): void
    {
        $server = new PhpCgiServer(PHP_BINARY);
        $this->createTestFile('index', '');

        $this->assertFalse($server->isAvailable());
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('PhpCgiServer does not work on Windows.');

        $this->start($server, new Request('GET', '/'));
    }

    /**
     * Unlike the built-in server, it doesn't work without one.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testIsNotAvailableWithoutAShell(): void
    {
        $output = $this->runCaller('try { $server->checkAvailability(); } catch (n5s\HttpCli\Exception\ConnectException $e) { echo $e->getMessage(); }', phpOptions: ['-d', 'open_basedir=' . implode(PATH_SEPARATOR, [dirname(__DIR__, 2), realpath(sys_get_temp_dir()), self::getExecutable(PhpCgiServer::class)])])->getOutput();

        $this->assertSame('PhpCgiServer needs /bin/sh, which is missing or hidden by the open_basedir setting.', $output);
    }

    /**
     * The built-in server doesn't need it.
     */
    public function testIsNotAvailableWithoutTheFunctionThatEndsTheRequest(): void
    {
        $output = $this->runCaller('try { $server->checkAvailability(); } catch (n5s\HttpCli\Exception\ConnectException $e) { echo $e->getMessage(); }', phpOptions: ['-d', 'disable_functions=stream_socket_shutdown'])->getOutput();

        $this->assertSame('The server needs the function stream_socket_shutdown(), which is disabled.', $output);
    }

    /**
     * PHP can't wait for a file whose number is above FD_SETSIZE, which is 1024. The built-in server can't answer then.
     */
    #[RequiresPhpExtension('posix')]
    public function testDoesNotUseTheProcessorWhileItWaitsWithManyOpenFiles(): void
    {
        $this->createTestFile('index', '<?php usleep(1000000); echo "ok";');

        $output = $this->runCaller(<<<'PHP'
            posix_setrlimit(POSIX_RLIMIT_NOFILE, 2048, 2048);
            for ($files = []; count($files) < 1100;) {
                $files[] = fopen('/dev/null', 'r');
            }
            $getTime = static function (): float {
                $usage = getrusage();
                return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
            };
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            for ($start = $getTime(); ! $connection->isClosed();) {
                $server->select(1.0);
            }
            echo $connection->getContent(), ' ', $getTime() - $start < 0.5 ? 'idle' : 'busy';
            PHP
            , [
                // Its control socket has the same limit: it aborts php-cgi
                'XDEBUG_MODE' => 'off',
            ])->getOutput();

        $this->assertSame('ok idle', $output);
    }

    /**
     * php-cgi ends by itself only when the script does, whatever signal asks for it.
     */
    public function testKillsASleepingScriptAtOnce(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(30);');
        $server = $this->createServer();
        $times = [];

        // The machine can be busy once
        for ($i = 0; $i < 3 && min([...$times, 1]) > 0.2; $i++) {
            $connection = $this->start($server, new Request('GET', '/'));
            while (! is_file($this->tempDir . '/directory') && ! $connection->isClosed()) {
                $server->select(0.1);
            }

            $start = microtime(true);
            $server->stop($connection);
            $times[] = microtime(true) - $start;

            $this->assertNothingIsLeft();
            unlink($this->tempDir . '/directory');
        }

        $this->assertLessThan(0.2, min($times));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheCallerDoesNotCutTheBody(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            touch(dirname(__DIR__) . '/started');
            for ($i = 0; $i < 2000 && ! is_file(dirname(__DIR__) . '/copied'); $i++) {
                usleep(5000);
            }
            echo strlen(file_get_contents('php://input'));
            PHP);

        $output = $this->runCaller(<<<'PHP'
            $connection = $server->start(new n5s\HttpCli\Request\Request('PUT', '/', [], str_repeat('a', 3_000_000)), $script, dirname($script->realPath), []);
            while (! is_file(dirname($script->realPath, 2) . '/started') && ! $connection->isClosed()) {
                $server->select(0.1);
            }
            echo $connection->isSending() ? 'sending ' : 'sent ';
            $id = pcntl_fork();
            if ($id === 0) {
                $server->select(0.0);
                exit;
            }
            pcntl_waitpid($id, $status);
            touch(dirname($script->realPath, 2) . '/copied');
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent();
            PHP)->getOutput();

        $this->assertSame('sending 3000000', $output);
    }

    public function testTheErrorOutput(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            file_put_contents('php://stderr', "direct\n");
            file_put_contents('php://stdout', "standard output\n");
            error_log('logged');
            echo 'ok';
            PHP);

        $connection = $this->send($this->createServer(['-d', 'log_errors=1', '-d', 'error_log=']), new Request('GET', '/'));

        $this->assertSame('ok', $connection->getContent());
        $this->assertSame("logged\ndirect\n", $connection->getErrorOutput());
    }

    public function testFailsWhenPhpEndsBeforeItListens(): void
    {
        // Skips the test where there is none
        $this->createServer();
        $this->createTestFile('index', '<?php echo "ok";');

        $file = $this->tempDir . '/php-cgi';
        file_put_contents($file, "#!/bin/sh\necho reason >&2\nexit 3");
        chmod($file, 0755);

        $connection = $this->send(new PhpCgiServer($file), new Request('GET', '/'));

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('PHP ended before it could receive the request: reason');
        $connection->getStatusCode();
    }

    /**
     * The one of a socket is limited by the system, which would cut it.
     */
    public function testRefusesALongTemporaryDirectory(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        mkdir($directory = $this->tempDir . '/' . str_repeat('a', 100));

        $output = $this->runCaller(<<<'PHP'
            try {
                $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            } catch (n5s\HttpCli\Exception\ConnectException $e) {
                echo $e->getMessage(), json_encode($server->isAvailable());
            }
            PHP
            , [
                'TMPDIR' => $directory,
            ])->getOutput();

        $this->assertMatchesRegularExpression('~^The path of the socket of php-cgi is too long, \d+ bytes instead of 10[37]: "' . preg_quote((string) realpath($directory), '~') . '/n5s-http-cli-\w+/\w+/s"\. Choose a shorter temporary directory, with the TMPDIR variable for example\.false$~D', $output);
        $this->assertSame([], glob($directory . '/n5s*') ?: []);
    }

    /**
     * Neither the shell that starts php-cgi nor PHP reads something else in it than a path.
     */
    public function testTheTemporaryDirectoryIsOnlyAPath(): void
    {
        $this->createTestFile('index', '<?php $isStarted = session_start(); echo ini_get("upload_tmp_dir"), $isStarted ? " started" : "";');
        // Not in the one of the test, whose path is too long for a socket
        mkdir($directory = '/tmp/' . bin2hex(random_bytes(3)) . ' "\'; $HOME`#(\\');

        try {
            $output = $this->runCaller(<<<'PHP'
                $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), [], new n5s\HttpCli\Request\TransferOptions(session: []));
                while (! $connection->isClosed()) {
                    $server->select(1.0);
                }
                echo $connection->getContent();
                PHP
                , [
                    'TMPDIR' => $directory,
                ])->getOutput();

            $this->assertStringStartsWith(realpath($directory) . '/n5s-http-cli-', $output);
            $this->assertStringEndsWith(' started', $output);
            $this->assertSame(['.', '..'], scandir($directory));
        } finally {
            (new TemporaryDirectory($directory))->remove();
        }
    }

    /**
     * As behind a web server: it is known by the name of the link, and runs in the directory of the link.
     */
    public function testAScriptThatIsALink(): void
    {
        $server = $this->createServer();
        $this->createDirectory('real');
        $this->createTestFile('real/page', '<?php echo json_encode([$_SERVER["SCRIPT_FILENAME"], getcwd(), __FILE__, $_SERVER["PATH_INFO"]]);');
        symlink($this->testDocumentRoot . '/real/page.php', $this->testDocumentRoot . '/link.php');
        $documentRoot = (string) realpath($this->testDocumentRoot);

        $response = (new Client($documentRoot, server: $server))->request('GET', '/link.php/a');

        $this->assertSame([$documentRoot . '/link.php', $documentRoot, $documentRoot . '/real/page.php', '/a'], json_decode($response->getContent(), true));
    }

    /**
     * Each of them makes php-cgi take the file to run from another variable than SCRIPT_FILENAME.
     */
    #[TestWith(['cgi.fix_pathinfo=0', '/index.php/other.php'])]
    #[TestWith(['doc_root="%s/sub"', '/index.php'])]
    // A user that exists
    #[TestWith(['user_dir=public_html', '/~root/index.php'])]
    public function testNoSettingChangesTheScript(string $setting, string $url): void
    {
        $this->createDirectory('sub');
        $this->createDirectory('~root');
        $this->createTestFile('index', '<?php echo "index";');
        $this->createTestFile('~root/index', '<?php echo "index";');
        $this->createTestFile('other', '<?php echo "other";');
        $this->createTestFile('sub/index', '<?php echo "other";');
        $server = $this->createServer(['-d', sprintf($setting, $this->testDocumentRoot)]);

        $connection = $this->send($server, new Request('GET', $url));

        $this->assertSame('index', $connection->getContent());
    }

    public function testRefusesAnotherScriptInTheServerParams(): void
    {
        $file = $this->createTestFile('index', '<?php echo "ok";');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SCRIPT_FILENAME');

        $this->createServer()->start(new Request('GET', '/'), new Script((string) realpath($file), '/index.php'), $this->testDocumentRoot, [
            'SCRIPT_FILENAME' => $this->testDocumentRoot . '/other.php',
        ]);
    }

    /**
     * php-cgi adds its environment to $_SERVER, and reads QUERY_STRING there before it reads its own options.
     */
    public function testTheEnvironmentIsNotARequest(): void
    {
        $this->createTestFile('index', '<?php echo json_encode(array_map(static fn (string $name) => $_SERVER[$name] ?? null, ["HTTPS", "HTTP_PROXY", "HTTP_X_A", "REDIRECT_URL", "CONTENT_LENGTH", "PATH_INFO", "PATH_TRANSLATED", "ORIG_PATH_INFO", "PHP_AUTH_USER", "AUTH_TYPE", "REMOTE_USER", "REMOTE_IDENT", "QUERY_STRING", "TEST_VARIABLE", "TEST_ADDED"]));');
        $code = <<<'PHP'
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/?a'), $script, dirname($script->realPath), []);
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent();
            PHP;

        $output = $this->runCaller($code, [
            'HTTPS' => 'on',
            'HTTP_PROXY' => 'http://example.com',
            'HTTP_X_A' => 'a',
            'REDIRECT_URL' => '/other.php',
            'CONTENT_LENGTH' => '5',
            'PATH_INFO' => '/other.php',
            'PATH_TRANSLATED' => '/other.php',
            'ORIG_PATH_INFO' => '/other.php',
            'PHP_AUTH_USER' => 'admin',
            'AUTH_TYPE' => 'Basic',
            'REMOTE_USER' => 'admin',
            'REMOTE_IDENT' => 'admin',
            'QUERY_STRING' => '-x',
            'TEST_VARIABLE' => 'variable',
        ], env: [
            'TEST_ADDED' => 'added',
            'REMOTE_IDENT' => 'given',
        ])->getOutput();

        $this->assertSame('[null,null,null,null,null,null,null,null,null,null,null,"given","a","variable","added"]', $output);
    }

    /**
     * php-cgi refuses to start with them, or reads its options there.
     */
    #[TestWith(['GATEWAY_INTERFACE'])]
    #[TestWith(['QUERY_STRING'])]
    #[TestWith(['REQUEST_METHOD'])]
    #[TestWith(['SERVER_NAME'])]
    #[TestWith(['SERVER_SOFTWARE'])]
    public function testRefusesAnEnvironmentThatDescribesARequest(string $name): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $this->assertSame('ok', $this->send($this->createServer(env: [
            $name => false,
        ]), new Request('GET', '/'))->getContent());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($name);

        $this->createServer(env: [
            $name => 'a',
        ]);
    }

    public function testRefusesAResponseThatWasMadeWithoutTheSession(): void
    {
        $this->createTestFile('index', '<?php session_start(); echo "ok";');
        file_put_contents($this->testDocumentRoot . '/.user.ini', 'auto_prepend_file=');
        $server = $this->createServer();

        $this->assertSame('ok', $this->send($server, new Request('GET', '/'))->getContent());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('auto_prepend_file');
        $this->send($server, new Request('GET', '/'), new TransferOptions(session: []))->getContent();
    }

    public function testTellsWhyTheSessionCouldNotBeGiven(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $server = $this->createServer(['-d', 'open_basedir="' . $this->testDocumentRoot . '"', '-d', 'log_errors=1', '-d', 'error_log=']);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('open_basedir restriction in effect');

        $this->send($server, new Request('GET', '/'), new TransferOptions(session: []))->getContent();
    }

    public function testTheScriptSeesNothingOfTheClientWithoutASession(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([get_included_files() === [__FILE__], ini_get("auto_prepend_file"), get_cfg_var("n5s_http_cli.session"), array_keys(array_diff_key(get_defined_vars(), array_flip(["_GET", "_POST", "_COOKIE", "_FILES", "_SERVER", "_REQUEST", "_ENV", "argv", "argc"])))]);');
        $server = $this->createServer(['-d', 'auto_prepend_file=']);

        $this->assertSame('[true,"",false,[]]', $this->send($server, new Request('GET', '/'))->getContent());
    }

    public function testTheScriptGetsNoVariableWithASession(): void
    {
        $this->createTestFile('index', '<?php echo json_encode(array_values(array_diff(array_keys(get_defined_vars()), ["_GET", "_POST", "_COOKIE", "_FILES", "_SERVER", "_REQUEST", "_ENV", "argv", "argc"]))), json_encode(preg_grep("/n5s/", array_map(strval(...), array_filter($_SERVER, static fn ($name) => ! in_array($name, ["DOCUMENT_ROOT", "SCRIPT_FILENAME", "SERVER_SOFTWARE", "PWD", "TEST_ROOT"], true), ARRAY_FILTER_USE_KEY))));');

        $this->assertSame('[][]', $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(session: []))->getContent());
    }

    /**
     * PHP_BINARY is not always the one of the command line, and Debian adds the version to the names.
     */
    #[TestWith(['php', 'php-cgi'])]
    #[TestWith(['php8.9', 'php-cgi8.9'])]
    #[TestWith(['php-fpm8.9', 'php-cgi8.9'])]
    #[TestWith(['another', 'php-cgi' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION])]
    public function testFindsPhpCgiNextToPhp(string $php, string $phpCgi): void
    {
        $file = $this->tempDir . '/' . $phpCgi;
        file_put_contents($file, "#!/bin/sh\necho \"\$0\" > \"\$TEST_FILE\"\nexec " . escapeshellarg(self::getExecutable(PhpCgiServer::class)) . ' "$@"');
        chmod($file, 0755);

        $this->assertSame('available: ok', $this->runWithPhpBinary($php, [
            'TEST_FILE' => $this->tempDir . '/found',
        ]));
        $this->assertStringEndsWith('/' . $phpCgi . "\n", (string) file_get_contents($this->tempDir . '/found'));
    }

    public function testFailsWithoutPhpCgi(): void
    {
        self::getExecutable(PhpCgiServer::class);

        $this->assertSame(sprintf(
            'not available: php-cgi was not found next to %s/php8.9 nor in %s. Install it (Debian and Ubuntu: php%d.%d-cgi; the Docker images of PHP have it in the "cli" variant only), or give its path to PhpCgiServer.',
            realpath($this->tempDir),
            PHP_BINDIR,
            PHP_MAJOR_VERSION,
            PHP_MINOR_VERSION
        ), $this->runWithPhpBinary('php8.9'));
    }

    protected function createServer(array $phpOptions = [], array $env = []): ServerInterface
    {
        return self::createServerOf(PhpCgiServer::class, $phpOptions, $env);
    }

    /**
     * Sends a request with a PHP that has another path, given by the shell: a copy or a link would not work.
     *
     * @param array<string, string> $environment
     */
    private function runWithPhpBinary(string $name, array $environment = []): string
    {
        if (! is_executable('/bin/bash')) {
            $this->markTestSkipped('Only some shells can change the name of a program');
        }

        $this->createTestFile('index', '<?php echo "ok";');
        $path = $this->tempDir . '/' . $name;
        touch($path);
        chmod($path, 0755);

        return (new Process(['/bin/bash', '-c', 'exec -a "$0" "$@"', $path, PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            $server = new n5s\HttpCli\Server\PhpCgiServer();
            echo $server->isAvailable() ? 'available: ' : 'not available: ';
            try {
                echo (new n5s\HttpCli\Client($argv[2], server: $server))->request('GET', '/')->getContent();
            } catch (n5s\HttpCli\Exception\ConnectException $e) {
                echo $e->getMessage();
            }
            PHP
            , dirname(__DIR__, 2) . '/vendor/autoload.php', $this->testDocumentRoot], env: $environment))->mustRun()->getOutput();
    }
}
