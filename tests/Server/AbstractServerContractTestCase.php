<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * What every server does, where each one has its own way to do it.
 */
abstract class AbstractServerContractTestCase extends AbstractServerTestCase
{
    protected const string PHP_SAPI = '';

    /**
     * @param list<string> $phpOptions
     */
    abstract protected function createServer(array $phpOptions = []): ServerInterface;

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

    public function testTheRequestFailsWhenItReachesItsTimeout(): void
    {
        $this->createTestFile('index', '<?php sleep(3);');

        $connection = $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(timeout: 0.5));

        $this->assertTimeout($connection, isIdle: false);
    }

    public function testTheRequestFailsWhenNothingComesForTooLong(): void
    {
        $this->createTestFile('index', '<?php sleep(3);');

        $connection = $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(idleTimeout: 0.5));

        $this->assertTimeout($connection, isIdle: true);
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

    public function testRunsTheScriptsOfSeveralDocumentRoots(): void
    {
        $server = $this->createServer();
        $connections = [];

        foreach (['a', 'b'] as $name) {
            $documentRoot = $this->createDirectory($name);
            $file = $this->createTestFile($name . '/index', '<?php echo basename(getcwd()), basename($_SERVER["DOCUMENT_ROOT"]);');
            $connections[] = $server->start(new Request('GET', '/'), new Script((string) realpath($file), '/index.php'), $documentRoot, [
                'REQUEST_METHOD' => 'GET',
                'DOCUMENT_ROOT' => $documentRoot,
            ]);
        }

        $this->wait($server, ...$connections);

        $this->assertSame(['aa', 'bb'], array_map(static fn (Connection $connection): string => $connection->getContent(), $connections));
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
            'REQUEST_METHOD' => 'GET',
            'DOCUMENT_ROOT' => $documentRoot,
        ]);
        $this->wait($server, $connection);

        $this->assertSame('ok', $connection->getContent());
        $this->assertSame(['index.php'], array_values(array_diff(scandir($documentRoot) ?: [], ['.', '..'])));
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
}
