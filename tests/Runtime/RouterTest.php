<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Runtime;

use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * What the router does with a request that doesn't come from the client, and what the script sees of it.
 */
final class RouterTest extends AbstractHttpCliTestCase
{
    private const string SECRET = '0123456789abcdef0123456789abcdef';

    private ?Process $process = null;

    protected function tearDown(): void
    {
        $this->process?->stop(1);

        parent::tearDown();
    }

    #[DataProvider('provideForeignTargets')]
    public function testRefusesARequestWithoutTheSecret(string $target): void
    {
        $this->createTestFile('index', '<?php echo "script";');
        $port = $this->start();

        $this->assertSame([403, "Forbidden.\n"], $this->request($port, $target));
        $this->assertTrue($this->process?->isRunning());
        $this->assertFileExists($this->tempDir . '/context');
        $this->assertSame([200, 'script'], $this->request($port, '/' . self::SECRET . '/'));
        $this->assertFileDoesNotExist($this->tempDir . '/context');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideForeignTargets(): iterable
    {
        yield 'no secret' => ['/'];
        yield 'name of the script' => ['/index.php'];
        yield 'another secret' => ['/' . str_repeat('0', 32) . '/'];
        yield 'start of the secret' => ['/' . substr(self::SECRET, 0, 31) . '/'];
        yield 'secret with something after' => ['/' . self::SECRET . '0/'];
        yield 'second segment' => ['/a/' . self::SECRET . '/'];
        yield 'after an empty segment' => ['//' . self::SECRET . '/'];
        yield 'query' => ['/?' . self::SECRET];
        yield 'absolute URL' => ['http://localhost/' . self::SECRET . '/'];
    }

    /**
     * PHP doesn't say which URL it has received then.
     */
    public function testTellsWhichSettingItNeeds(): void
    {
        $this->createTestFile('index', '<?php echo "script";');
        $port = $this->start(['-d', 'variables_order=GPC']);

        $this->assertSame([500, "The built-in server needs \"S\" in the variables_order setting of PHP.\n"], $this->request($port, '/' . self::SECRET . '/'));
    }

    public function testAnswersWhileOthersAreConnected(): void
    {
        $this->createTestFile('index', '<?php echo "script";');
        $port = $this->start();
        $silent = stream_socket_client('tcp://127.0.0.1:' . $port);
        $unfinished = stream_socket_client('tcp://127.0.0.1:' . $port);
        $this->assertIsResource($silent);
        $this->assertIsResource($unfinished);
        fwrite($unfinished, "POST /x HTTP/1.1\r\nHost: localhost\r\nContent-Length: 1000\r\n\r\npart");

        $this->assertSame([200, 'script'], $this->request($port, '/' . self::SECRET . '/'));
    }

    #[DataProvider('provideInvalidContexts')]
    public function testRefusesEverythingWithoutAValidContext(string|false $context): void
    {
        $this->createTestFile('index', '<?php echo "script";');
        $port = $this->start([], $context);

        foreach (['/', '//', '/' . self::SECRET . '/'] as $target) {
            $this->assertSame([403, "Forbidden.\n"], $this->request($port, $target));
        }
    }

    /**
     * @return iterable<string, array{string|false}>
     */
    public static function provideInvalidContexts(): iterable
    {
        yield 'none' => [false];
        yield 'empty' => [''];
        yield 'not serialized' => ['*'];
        yield 'not an array' => [serialize(self::SECRET)];
        yield 'no secret' => [serialize([
            'script' => 'index.php',
        ])];
        yield 'empty secret' => [serialize([
            'secret' => '',
        ])];
        yield 'secret of another type' => [serialize([
            'secret' => true,
        ])];
    }

    public function testTheScriptSeesNothingOfTheRouter(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            $values = [array_keys(array_diff_key(get_defined_vars(), array_flip(['_GET', '_POST', '_COOKIE', '_FILES', '_SERVER', '_ENV', '_REQUEST', 'argv', 'argc'])))];
            $values[] = $_SERVER;
            $values[] = $_ENV;
            $values[] = getenv();
            $values[] = getallheaders();
            $values[] = headers_list();
            foreach (['REQUEST_URI', 'PHP_SELF', 'SCRIPT_NAME', 'PATH_INFO'] as $name) {
                $values[] = [filter_input(INPUT_SERVER, $name), filter_input(INPUT_ENV, $name), getenv($name)];
            }
            echo json_encode([
                'variables' => $values[0],
                'self' => $_SERVER['PHP_SELF'],
                'uri' => $_SERVER['REQUEST_URI'],
                'query' => $_SERVER['QUERY_STRING'],
                'removed' => isset($_SERVER['PATH_INFO']),
                'secret' => str_contains(serialize($values), '0123456789abcdef'),
                'file' => file_exists(get_cfg_var('n5s_http_cli.context')),
                'directory' => getcwd() === __DIR__,
                'wrappers' => preg_grep('/n5s/', stream_get_wrappers()),
            ]);
            PHP);

        [$statusCode, $content] = $this->request($this->start(['-d', 'variables_order=EGPCS']), '/' . self::SECRET . '/a/b?c');

        $this->assertSame(200, $statusCode);
        $this->assertSame([
            'variables' => [],
            'self' => '/index.php',
            'uri' => '/a/b?c',
            'query' => 'c',
            'removed' => false,
            'secret' => false,
            'file' => false,
            'directory' => true,
            'wrappers' => [],
        ], json_decode($content, true));
    }

    /**
     * @param array{int, string} $expected
     */
    #[DataProvider('provideScriptsThatReturn')]
    public function testAnswersWhenTheScriptLeavesTheFileToTheServer(string $code, array $expected): void
    {
        $this->createTestFile('index', '<?php ' . $code);

        $this->assertSame($expected, $this->request($this->start(), '/' . self::SECRET . '/app.css'));
    }

    /**
     * @return iterable<string, array{string, array{int, string}}>
     */
    public static function provideScriptsThatReturn(): iterable
    {
        yield 'false' => ['return false;', [404, "The script left this file to the web server: enable StaticFiles to get it.\n"]];
        yield 'false after some output' => ['echo "a"; return false;', [200, 'a']];
        yield 'false after some output under another buffer' => ['ob_start(); echo "a"; ob_start(); return false;', [200, 'a']];
        yield 'false after some output that is sent' => ['echo "a"; while (ob_get_level()) { ob_end_flush(); } flush(); return false;', [200, 'a']];
        yield 'false after a status' => ['http_response_code(202); return false;', [202, '']];
        yield 'false after a header' => ['header("X-A: 1"); return false;', [200, '']];
        yield 'false after a redirection' => ['header("Location: /"); return false;', [302, '']];
        yield 'another value' => ['return 0;', [200, '']];
        yield 'nothing' => ['', [200, '']];
    }

    #[DataProvider('provideFunctionsThatAHostDisables')]
    public function testWorksWithoutTheFunctionsThatAHostDisables(string $functions): void
    {
        $this->createTestFile('index', '<?php echo getcwd() === __DIR__ ? "script" : "other directory";');
        $port = $this->start(['-d', 'disable_functions=' . $functions, '-d', 'variables_order=EGPCS']);

        $this->assertSame([200, str_contains($functions, 'chdir') ? 'other directory' : 'script'], $this->request($port, '/' . self::SECRET . '/'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFunctionsThatAHostDisables(): iterable
    {
        yield 'getenv' => ['getenv'];
        yield 'unlink' => ['unlink'];
        yield 'posix_kill' => ['posix_kill'];
        yield 'getmypid' => ['getmypid'];
        yield 'all of them' => ['putenv,getenv,unlink,posix_kill,getmypid,chdir,exec,proc_open'];
    }

    public function testTheServerEndsAfterTheRequest(): void
    {
        if (! function_exists('posix_kill')) {
            $this->markTestSkipped('The server can not end by itself without posix_kill(): the client stops it');
        }

        $this->createTestFile('index', '<?php register_shutdown_function(static function () { echo "end"; });');

        $this->assertSame([200, 'end'], $this->request($this->start(), '/' . self::SECRET . '/'));
        $this->assertSame(0, $this->process?->wait());
    }

    /**
     * PHP does the same when nobody reads the response for too long, and its log says nothing of it.
     */
    #[TestWith(['send();'])]
    #[TestWith(['register_shutdown_function("send");'])]
    #[TestWith(['register_shutdown_function("send"); exit;'])]
    #[TestWith(['waitForTheEndOfTheConnection(); ob_start(); echo str_repeat("a", 20000000);'])]
    #[TestWith(['waitForTheEndOfTheConnection(); ob_start(static fn (string $output): string => $output); echo str_repeat("a", 20000000); exit;'])]
    public function testTellsWhenPhpGivesUpTheResponse(string $code): void
    {
        // PHP sees the end of a connection when it sends something for the second time. Windows takes a buffer of any
        // size at once, so the last one can not be the first.
        $functions = 'function send() { while (true) { echo str_repeat("a", 65536); } }'
            . 'function waitForTheEndOfTheConnection() { echo "a"; flush(); while (! is_file(dirname(__DIR__) . "/closed")) { usleep(10000); } echo "a"; flush(); usleep(300000); }';
        $this->createTestFile('index', '<?php ' . $functions . $code);
        $port = $this->start(['-d', 'output_buffering=0']);
        $socket = stream_socket_client('tcp://127.0.0.1:' . $port);
        $this->assertIsResource($socket);
        fwrite($socket, 'GET /' . self::SECRET . "/ HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $this->assertSame('H', fread($socket, 1));
        $this->assertFileDoesNotExist($this->tempDir . '/aborted');

        fclose($socket);
        touch($this->tempDir . '/closed');

        for ($i = 0; $i < 500 && ! is_file($this->tempDir . '/aborted'); $i++) {
            usleep(10000);
            clearstatcache();
        }
        $this->assertFileExists($this->tempDir . '/aborted');
    }

    public function testSaysNothingOfACompleteResponse(): void
    {
        $this->createTestFile('index', '<?php register_shutdown_function(static function () { echo str_repeat("a", 100000); });');
        $port = $this->start();

        [$statusCode, $body] = $this->request($port, '/' . self::SECRET . '/');
        $this->process?->stop(1);

        $this->assertSame([200, 100000], [$statusCode, strlen($body)]);
        $this->assertFileDoesNotExist($this->tempDir . '/aborted');
    }

    /**
     * @param list<string> $phpOptions
     */
    private function start(array $phpOptions = [], string|false|null $context = null): int
    {
        if ($context !== false) {
            file_put_contents($this->tempDir . '/context', $context ?? serialize([
                'secret' => self::SECRET,
                'script' => realpath($this->testDocumentRoot) . '/index.php',
                'directory' => realpath($this->testDocumentRoot),
                'server' => [
                    'SCRIPT_NAME' => '/index.php',
                    'PHP_SELF' => '/index.php',
                    'PATH_INFO' => null,
                ],
            ]));
            array_push($phpOptions, '-d', 'n5s_http_cli.context="' . addcslashes($this->tempDir . '/context', '"\\$') . '"');
        }

        $this->process = new Process(
            [PHP_BINARY, ...$phpOptions, '-S', '127.0.0.1:0', '-t', $this->testDocumentRoot, __DIR__ . '/../../src/Runtime/router.php'],
            $this->tempDir,
        );
        $this->process->start();
        $port = 0;
        $this->process->waitUntil(static function (string $type, string $output) use (&$port): bool {
            if (preg_match('/127\.0\.0\.1:(\d+)\) started/', $output, $matches) === 1) {
                $port = (int) $matches[1];
            }

            return $port > 0;
        });

        return $port;
    }

    /**
     * @return array{int, string}
     */
    private function request(int $port, string $target): array
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $port);
        $this->assertIsResource($socket);
        stream_set_timeout($socket, 10);
        fwrite($socket, "GET {$target} HTTP/1.1\r\nHost: localhost\r\n\r\n");
        [$head, $body] = explode("\r\n\r\n", (string) stream_get_contents($socket), 2) + [
            1 => '',
        ];

        return [(int) substr($head, 9, 3), $body];
    }
}
