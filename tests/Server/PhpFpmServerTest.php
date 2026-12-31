<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use BadMethodCallException;
use InvalidArgumentException;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\Connection\FastCgiConnection;
use n5s\HttpCli\Server\PhpFpmServer;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * What a script sees and sends is compared with a web server in the two conformance tests.
 */
final class PhpFpmServerTest extends AbstractServerContractTestCase
{
    protected const string PHP_SAPI = 'fpm-fcgi';

    /**
     * Says that it has started, then goes on until another file says so
     */
    private const string WAIT = '<?php touch(dirname(__DIR__) . "/started"); for ($i = 0; $i < 4000 && ! is_file(dirname(__DIR__) . "/go"); $i++) { usleep(5000); clearstatcache(); } ';

    /**
     * Writes more than the system keeps for a client that reads nothing, then says that it has ended
     */
    private const string WRITE = 'register_shutdown_function(static function (): void { touch(dirname(__DIR__) . "/end"); }); for ($i = 0; $i < 100; $i++) { echo str_repeat("a", 100000); flush(); }';

    public function testUsesAPoolThatListensOnAPort(): void
    {
        $this->createTestFile('index', '<?php echo strlen(file_get_contents("php://input")), " ", str_repeat("a", 1_000_000);');
        $pool = new PhpFpmPool(self::getExecutable(PhpFpmServer::class), address: '127.0.0.1:' . self::getFreePort());

        foreach ([$pool->address, substr($pool->address, 10), 'localhost' . substr($pool->address, 9)] as $address) {
            $connection = $this->send(new PhpFpmServer($address), new Request('PUT', '/', [], str_repeat('b', 3_000_000)));

            $this->assertSame('3000000 ' . str_repeat('a', 1_000_000), $connection->getContent());
        }
    }

    /**
     * Nothing listens there.
     */
    #[TestWith(['/nowhere/php fpm.sock', 'unix:///nowhere/php fpm.sock'])]
    #[TestWith(['unix:/nowhere/s', 'unix:///nowhere/s'])]
    #[TestWith(['unix:///nowhere/s', 'unix:///nowhere/s'])]
    #[TestWith(['127.0.0.1:1', 'tcp://127.0.0.1:1'])]
    #[TestWith(['localhost:1', 'tcp://localhost:1'])]
    #[TestWith(['[::1]:1', 'tcp://[::1]:1'])]
    #[TestWith(['1', 'tcp://127.0.0.1:1'])]
    public function testTheAddressIsTheOneOfTheListenDirective(string $address, string $expected): void
    {
        $exception = $this->getConnectException(new PhpFpmServer($address));

        $this->assertStringEndsWith(' (' . $expected . ')', $exception->getMessage());
    }

    #[DataProvider('provideInvalidAddresses')]
    public function testRefusesAnotherAddress(string $address): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not the address of a PHP-FPM pool. Give the value of its "listen" directive');

        new PhpFpmServer($address);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidAddresses(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => [' /run/php.sock'];
        yield 'relative path' => ['run/php.sock'];
        yield 'relative path with a prefix' => ['unix:php.sock'];
        yield 'root' => ['/'];
        yield 'NUL byte' => ["/run/php.sock\0"];
        yield 'abstract socket' => ["\0php"];
        yield 'NUL byte in a host' => ["127.0.0.1\0:9000"];
        yield 'line feed' => ["127.0.0.1:9000\n"];
        yield 'host without a port' => ['127.0.0.1'];
        yield 'port without a host' => [':9000'];
        yield 'port 0' => ['127.0.0.1:0'];
        yield 'port that is too large' => ['65536'];
        yield 'negative port' => ['-1'];
        yield 'IPv6 without brackets' => ['::1:9000'];
        yield 'path after the port' => ['127.0.0.1:9000/a'];
        yield 'user' => ['a@127.0.0.1:9000'];
        foreach (['ssl', 'tls', 'udp', 'udg', 'tcp', 'http', 'file', 'php'] as $transport) {
            yield $transport => [$transport . '://127.0.0.1:9000'];
        }
    }

    /**
     * PHP would cut it, and use another socket.
     */
    public function testRefusesAPathThatIsTooLongForASocket(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The path of the socket is too long, 109 bytes instead of 10');

        new PhpFpmServer('unix:/' . str_repeat('a', 108));
    }

    /**
     * Nothing is starting: it is not tried again.
     */
    public function testFailsAtOnceWhenNothingListens(): void
    {
        $this->skipWithoutUnixSocket();
        // Its server has ended, the file stays
        $server = stream_socket_server('unix://' . $this->tempDir . '/s');
        $this->assertIsResource($server);
        fclose($server);

        foreach ([
            'missing' => 'No such file or directory',
            's' => 'Connection refused',
        ] as $name => $reason) {
            $start = microtime(true);
            $exception = $this->getConnectException(new PhpFpmServer($this->tempDir . '/' . $name));

            $this->assertSame(sprintf('Could not connect to PHP: %s (unix://%s/%s)', $reason, $this->tempDir, $name), $exception->getMessage());
            $this->assertLessThan(5.0, microtime(true) - $start);
        }
    }

    #[RequiresPhpExtension('posix')]
    public function testFailsWithoutThePermission(): void
    {
        if (posix_getuid() === 0) {
            $this->markTestSkipped('The user root has all the permissions');
        }

        $server = stream_socket_server('unix://' . $this->tempDir . '/s');
        chmod($this->tempDir . '/s', 0);

        $this->assertStringContainsString('Permission denied', $this->getConnectException(new PhpFpmServer($this->tempDir . '/s'))->getMessage());
        $this->assertIsResource($server);
    }

    public function testIsAvailableWhenThePoolAnswers(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $pool = $this->createPool();
        $server = new PhpFpmServer($pool->address);

        // The only worker is free again each time
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($server->isAvailable());
        }

        $this->assertSame('ok', $this->send($server, new Request('GET', '/'))->getContent());
        $this->assertTrue($server->isAvailable());
    }

    public function testIsNotAvailableWhenNothingListens(): void
    {
        $server = new PhpFpmServer('127.0.0.1:1');

        $this->assertFalse($server->isAvailable());
        $this->expectException(ConnectException::class);
        // The reason between them is the one of the system
        $this->expectExceptionMessageMatches('~^Could not connect to PHP: .+ \(tcp://127\.0\.0\.1:1\)$~D');
        $server->checkAvailability();
    }

    /**
     * Some hosts disable them.
     */
    #[TestWith(['restore_error_handler'])]
    #[TestWith(['set_error_handler'])]
    #[TestWith(['stream_select'])]
    #[TestWith(['stream_socket_client'])]
    #[TestWith(['stream_socket_shutdown'])]
    public function testIsNotAvailableWithoutAFunctionItNeeds(string $function): void
    {
        $this->createTestFile('index', '');

        $output = $this->runCallerWith(PhpFpmServer::class, ['127.0.0.1:1'], <<<'PHP'
            echo json_encode($server->isAvailable());
            try {
                $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            } catch (n5s\HttpCli\Exception\ConnectException $e) {
                echo "\n", $e->getMessage();
            }
            PHP
            , phpOptions: ['-d', 'disable_functions=' . $function])->getOutput();

        $this->assertSame("false\nThe server needs the function " . $function . '(), which is disabled.', $output);
    }

    /**
     * Some hosts disable it, and only a server that starts PHP needs it.
     */
    public function testWorksWithoutUsleep(): void
    {
        $this->createTestFile('index', '<?php usleep(100000); echo "ok";');

        $output = $this->runCaller(<<<'PHP'
            echo json_encode($server->isAvailable()), ' ';
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), ['REQUEST_METHOD' => 'GET']);
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent();
            PHP
            , ['-d', 'disable_functions=usleep'])->getOutput();

        $this->assertSame('true ok', $output);
    }

    /**
     * Nothing can be waited for with stream_select() in both cases.
     */
    #[TestWith([''])]
    #[TestWith(['usleep'])]
    #[RequiresPhpExtension('posix')]
    public function testWorksWithManyOpenFiles(string $disabledFunctions): void
    {
        $this->createTestFile('index', '<?php usleep(100000); echo "ok";');

        $output = $this->runCaller(<<<'PHP'
            posix_setrlimit(POSIX_RLIMIT_NOFILE, 2048, 2048);
            for ($files = []; count($files) < 1100;) {
                $files[] = fopen('/dev/null', 'r');
            }
            echo json_encode($server->isAvailable()), ' ';
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), ['REQUEST_METHOD' => 'GET']);
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent();
            PHP
            , ['-d', 'disable_functions=' . $disabledFunctions])->getOutput();

        $this->assertSame('true ok', $output);
    }

    /**
     * It is there, and a request waits for a worker. Another server would run the script as another user.
     */
    public function testIsAvailableWhenAllTheWorkersAreBusy(): void
    {
        $this->createTestFile('index', self::WAIT . 'echo "ok";');
        $pool = $this->createPool();
        $server = new PhpFpmServer($pool->address);
        $connection = $this->start($server, new Request('GET', '/'));
        $this->waitUntilStarted($server);

        $this->assertTrue($server->isAvailable());

        touch($this->tempDir . '/go');
        $this->wait($server, $connection);
        $this->assertSame('ok', $connection->getContent());
        $this->assertTrue($server->isAvailable());
    }

    /**
     * Many programs listen on the port 9000. Most web servers answer only once they get the end of a line.
     *
     * @param string $answer Empty for a program that closes the connection
     */
    #[TestWith(['HTTP/1.1 400 Bad Request'])]
    #[TestWith([''])]
    public function testIsNotAvailableWhenAnotherProgramListens(string $answer): void
    {
        $program = new Process([PHP_BINARY, '-r', <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            while ($connection = stream_socket_accept($server, 30)) {
                fgets($connection);
                fwrite($connection, $argv[1]);
                fclose($connection);
            }
            PHP
            , '--', $answer]);
        $program->start();
        $program->waitUntil(static fn (string $type, string $data): bool => str_contains($data, "\n"));
        $address = trim($program->getOutput());
        $server = new PhpFpmServer($address);

        $this->assertFalse($server->isAvailable());
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Another program than PHP-FPM listens there (tcp://' . $address . ').');
        $server->checkAvailability();
    }

    /**
     * No worker takes the requests, and the system refuses the ones it can't keep. For a port, Linux makes them wait
     * instead, and macOS sometimes opens the connection before it resets it.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAFullQueueDoesNotBlock(bool $isPort): void
    {
        $this->skipWithoutUnixSocket();
        $this->createTestFile('index', '');
        $context = stream_context_create([
            'socket' => [
                'backlog' => 1,
            ],
        ]);
        $pool = stream_socket_server($isPort ? 'tcp://127.0.0.1:0' : 'unix://' . $this->tempDir . '/s', context: $context);
        $this->assertIsResource($pool);
        $server = new PhpFpmServer((string) stream_socket_get_name($pool, false));
        $connections = [];
        $exception = null;

        for ($i = 0; $i < 10 && $exception === null; $i++) {
            $start = microtime(true);

            try {
                $connections[] = $this->start($server, new Request('GET', '/'), new TransferOptions(timeout: 60.0, idleTimeout: 0.3));
            } catch (ConnectException $exception) {
                // Five seconds without the limit of the request
                $this->assertLessThan(3.0, microtime(true) - $start);
            }
        }

        $this->assertNotSame([], $connections);
        $this->wait($server, ...$connections);
        $this->assertTimeout($connections[0], isIdle: true);

        if ($isPort && PHP_OS_FAMILY === 'Darwin') {
            $statusCodes = array_map(static function (Connection $connection): ?int {
                try {
                    return $connection->getStatusCode();
                } catch (TimeoutException) {
                    return null;
                }
            }, $connections);
            $this->assertTrue($exception !== null || in_array(500, $statusCodes, true));
        } else {
            $this->assertInstanceOf(ConnectException::class, $exception);
        }
    }

    /**
     * The wait is the one of the pool, unlike the one of a request that has no connection yet.
     */
    public function testARequestThatWaitsForAWorkerReachesItsLimits(): void
    {
        $this->createTestFile('index', self::WAIT . 'file_put_contents(dirname(__DIR__) . "/log", $_GET["n"], FILE_APPEND); echo "ok";');
        $pool = $this->createPool();
        $server = new PhpFpmServer($pool->address);
        $running = $this->start($server, new Request('GET', '/?n=1'));
        $this->waitUntilStarted($server);

        $timeout = $this->start($server, new Request('GET', '/?n=2'), new TransferOptions(timeout: 0.3));
        $idleTimeout = $this->start($server, new Request('GET', '/?n=3'), new TransferOptions(idleTimeout: 0.3));
        $this->wait($server, $timeout, $idleTimeout);

        $this->assertTimeout($timeout, isIdle: false);
        $this->assertTimeout($idleTimeout, isIdle: true);
        touch($this->tempDir . '/go');
        $this->assertSame('ok', $this->send($server, new Request('GET', '/?n=4'))->getContent());
        $this->assertSame('ok', $running->getContent());
        // The pool has them already: they run for nobody
        $this->assertSame('1234', file_get_contents($this->tempDir . '/log'));
    }

    /**
     * Only its connection is closed.
     */
    public function testAScriptGoesOnAfterTheTimeout(): void
    {
        $this->createTestFile('index', self::WAIT . 'touch(dirname(__DIR__) . "/end");');
        $this->createTestFile('other', '<?php echo is_file(dirname(__DIR__) . "/end") ? "after" : "before";');
        $pool = $this->createPool();
        $server = new PhpFpmServer($pool->address);

        $connection = $this->start($server, new Request('GET', '/'), new TransferOptions(timeout: 0.3));
        $this->wait($server, $connection);

        $this->assertTimeout($connection, isIdle: false);
        $this->assertFileExists($this->tempDir . '/started');
        $this->assertFileDoesNotExist($this->tempDir . '/end');
        touch($this->tempDir . '/go');
        $this->assertSame('after', $this->send($server, new Request('GET', '/other.php'))->getContent());
    }

    /**
     * PHP would wait for another program that has a copy of the socket.
     */
    public function testAScriptDoesNotWaitForAnAbandonedRequest(): void
    {
        $this->createTestFile('index', self::WAIT . self::WRITE);
        $server = $this->createServer();
        $connection = $this->start($server, new Request('GET', '/'));
        $this->waitUntilStarted($server);
        $program = new Process(['sleep', '60']);
        $program->start();

        try {
            $server->stop($connection);
            touch($this->tempDir . '/go');

            $this->assertTrue($connection->isClosed());
            $this->assertFileAppears($this->tempDir . '/end');
            $this->assertTrue($program->isRunning());
        } finally {
            $program->stop(0);
        }
    }

    public function testAnswersForAWorkerThatDiesWithoutAResponse(): void
    {
        $this->createTestFile('index', '<?php if (isset($_GET["die"])) { header("X-A: 1"); echo "a"; posix_kill(getmypid(), 9); } echo "ok";');
        $server = $this->createServer(['-d', 'output_buffering=4096']);

        $connection = $this->send($server, new Request('GET', '/?die'));

        $this->assertSame([500, 'Internal Server Error', [], ''], [$connection->getStatusCode(), $connection->getReasonPhrase(), $connection->getHeaders(), $connection->getContent()]);
        $this->assertSame("PHP ended before it sent a response.\n", $connection->getErrorOutput());
        // Another worker replaces it
        $this->assertSame('ok', $this->send($server, new Request('GET', '/'))->getContent());
    }

    /**
     * The rest goes to the log of the pool. So does everything without fastcgi.logging, as in the Docker images of PHP.
     */
    public function testTheErrorOutputIsTheOneOfTheResponse(): void
    {
        $this->createTestFile('index', '<?php file_put_contents("php://stderr", "direct"); error_log("logged"); unknown_function();');

        $connection = $this->send($this->createServer(['-d', 'fastcgi.logging=1', '-d', 'log_errors=1', '-d', 'error_log=', '-d', 'display_errors=0']), new Request('GET', '/'));

        $this->assertSame([500, ''], [$connection->getStatusCode(), $connection->getContent()]);
        $this->assertStringStartsWith('PHP message: logged', $connection->getErrorOutput());
        $this->assertStringContainsString('Call to undefined function unknown_function()', $connection->getErrorOutput());
        $this->assertStringNotContainsString('direct', $connection->getErrorOutput());
    }

    public function testTheScriptCanFinishItsResponse(): void
    {
        $this->createTestFile('index', '<?php echo "ok"; fastcgi_finish_request(); echo "lost"; ' . substr(self::WAIT, 5) . 'touch(dirname(__DIR__) . "/end");');

        $connection = $this->send($this->createServer(), new Request('GET', '/'));

        $this->assertSame('ok', $connection->getContent());
        $this->assertFileDoesNotExist($this->tempDir . '/end');
        touch($this->tempDir . '/go');
        $this->assertFileAppears($this->tempDir . '/end');
    }

    /**
     * It would stay in the worker for the requests of the real site.
     */
    public function testNoSettingGoesToThePool(): void
    {
        $this->createTestFile('index', '<?php echo getmypid(), " ", ini_get("memory_limit"), json_encode(preg_grep("/^PHP_(ADMIN_)?VALUE$/", array_keys($_SERVER)));');
        $file = (string) realpath($this->testDocumentRoot . '/index.php');
        $pool = $this->createPool(['-d', 'memory_limit=99M']);
        $server = new PhpFpmServer($pool->address);
        $expected = $this->send($server, new Request('GET', '/'))->getContent();
        $this->assertStringEndsWith(' 99M[]', $expected);

        foreach (['PHP_VALUE', 'PHP_ADMIN_VALUE'] as $name) {
            $value = 'memory_limit=77M';
            $serverParams = [
                $name => $value,
            ];

            try {
                (new Client($this->testDocumentRoot, serverParams: $serverParams, server: $server))->request('GET', '/');
                $this->fail('It would be sent');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }

            foreach ([$name, strtr($name, '_', '-'), 'HTTP_' . $name] as $header) {
                $this->assertSame($expected, $this->send($server, new Request('GET', '/', [[$header, $value]]))->getContent());
            }

            $this->assertSame($expected, $this->send($server, new Request('GET', '/'))->getContent());
        }

        // What the test looks for: it is there with the same worker
        $connection = new FastCgiConnection(new Request('GET', '/'), [
            'SCRIPT_FILENAME' => $file,
            'REQUEST_METHOD' => 'GET',
            'PHP_VALUE' => 'memory_limit=77M',
        ], new TransferOptions());
        $connection->open('unix://' . $pool->address);
        while (! $connection->isEnded()) {
            $connection->write();
            $connection->read();
            usleep(1000);
        }
        $this->assertSame(str_replace('99M', '77M', $expected), $this->send($server, new Request('GET', '/'))->getContent());
    }

    /**
     * Some guides give this value to a pool: PHP then runs the file of PATH_TRANSLATED.
     */
    #[TestWith([[]])]
    #[TestWith([['PATH_TRANSLATED']])]
    public function testNoOtherScriptRunsWithoutFixPathInfo(array $names): void
    {
        $this->createTestFile('index', '<?php echo "index ", $_SERVER["PATH_INFO"];');
        $other = $this->createTestFile('other', '<?php echo "other";');
        $client = new Client($this->testDocumentRoot, serverParams: array_fill_keys($names, $other), server: $this->createServer(['-d', 'cgi.fix_pathinfo=0']));

        $this->assertSame('index /other.php', $client->request('GET', '/index.php/other.php')->getContent());
    }

    public function testRefusesAnotherScriptInTheServerParams(): void
    {
        $file = $this->createTestFile('index', '<?php echo "ok";');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SCRIPT_FILENAME');

        (new PhpFpmServer('/nowhere'))->start(new Request('GET', '/'), new Script((string) realpath($file), '/index.php'), $this->testDocumentRoot, [
            'SCRIPT_FILENAME' => $this->testDocumentRoot . '/other.php',
        ]);
    }

    /**
     * PHP keeps the sessions itself.
     */
    public function testAClientWithoutASessionUsesTheOnesOfThePool(): void
    {
        $this->createTestFile('index', '<?php session_start(); echo $_SESSION["count"] = ($_SESSION["count"] ?? 0) + 1;');
        $client = new Client($this->testDocumentRoot, server: $this->createServer());

        $first = $client->request('GET', '/');
        $this->assertSame('1', $first->getContent());
        $this->assertNull($first->getSession());
        $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID)=([^;]+);/m', implode("\n", $first->getHeaders()), $matches));

        $second = $client->request('GET', '/', RequestOptions::create()->cookies([
            $matches[1] => $matches[2],
        ])->build());
        $this->assertSame('2', $second->getContent());
        $this->assertNull($second->getSession());
    }

    /**
     * An empty one too: the script could find the one of a cookie instead. Nothing is sent, not even to know if the pool
     * is there, and it doesn't depend on what the URL gives.
     */
    #[TestWith([[]])]
    #[TestWith([[
        'a' => 1,
    ]])]
    #[TestWith([[], '/style.css'])]
    #[TestWith([[], '/missing'])]
    public function testRefusesToGiveASession(array $session, string $url = '/'): void
    {
        $this->createTestFile('index', '');
        file_put_contents($this->testDocumentRoot . '/style.css', 'a {}');
        $client = new Client($this->testDocumentRoot, frontController: null, staticFiles: new StaticFiles(), server: new PhpFpmServer('/nowhere'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The server can not give a session to the script, PHP-FPM keeps its own ones');

        $client->request('GET', $url, RequestOptions::create()->session($session)->build());
    }

    /**
     * What a site that sends requests to itself can do: no worker is left for the second one, that the first one waits for.
     */
    public function testAScriptThatWaitsForItsOwnPoolReachesItsTimeout(): void
    {
        $this->createTestFile('inner', '<?php echo "inner";');
        $this->createTestFile('index', <<<'PHP'
            <?php
            require $_GET['autoload'];
            $client = new n5s\HttpCli\Client(__DIR__, server: new n5s\HttpCli\Server\PhpFpmServer($_GET['address']));
            try {
                echo $client->request('GET', '/inner.php', new n5s\HttpCli\Request\RequestOptions(timeout: (float) $_GET['timeout']))->getContent();
            } catch (n5s\HttpCli\Exception\TimeoutException) {
                echo 'timeout';
            }
            PHP);
        $send = fn (PhpFpmPool $pool, int|float $timeout): string => $this->send(new PhpFpmServer($pool->address), new Request('GET', '/?' . http_build_query([
            'autoload' => dirname(__DIR__, 2) . '/vendor/autoload.php',
            'address' => $pool->address,
            'timeout' => $timeout,
        ])))->getContent();

        $this->assertSame('timeout', $send($this->createPool(), 0.3));
        $this->assertSame('inner', $send(PhpFpmPool::getShared(self::getExecutable(PhpFpmServer::class)), 20));
    }

    public function testACloneHasNoRequest(): void
    {
        $this->createTestFile('index', self::WAIT . 'echo "ok";');
        $server = $this->createServer();
        $connection = $this->start($server, new Request('GET', '/'));
        $this->waitUntilStarted($server);

        $clone = clone $server;
        $clone->stop($connection);
        touch($this->tempDir . '/go');
        $this->assertSame('ok', $this->send($clone, new Request('GET', '/'))->getContent());
        unset($clone);

        $this->assertFalse($connection->isClosed());
        $this->wait($server, $connection);
        $this->assertSame('ok', $connection->getContent());
    }

    public function testCanNotBeSerialized(): void
    {
        $this->expectException(BadMethodCallException::class);

        serialize(new PhpFpmServer('/nowhere'));
    }

    #[RequiresPhpExtension('pcntl')]
    public function testACopyOfTheCallerLeavesItsRequests(): void
    {
        $this->createTestFile('index', self::WAIT . 'echo strlen(file_get_contents("php://input"));');

        $output = $this->runCaller(<<<'PHP'
            $directory = dirname($script->realPath, 2);
            $connection = $server->start(new n5s\HttpCli\Request\Request('PUT', '/', [], str_repeat('a', 3_000_000)), $script, dirname($script->realPath), ['REQUEST_METHOD' => 'PUT']);
            while (! is_file($directory . '/started') && ! $connection->isClosed()) {
                $server->select(0.1);
            }
            foreach (['select', 'stop', 'exit'] as $action) {
                $id = pcntl_fork();
                if ($id === 0) {
                    $action === 'select' && $server->select(0.0);
                    $action === 'stop' && $server->stop($connection);
                    exit;
                }
                pcntl_waitpid($id, $status);
            }
            touch($directory . '/go');
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent();
            PHP)->getOutput();

        $this->assertSame('3000000', $output);
    }

    /**
     * Its destructors don't run after a fatal error: the system closes the connection.
     */
    #[TestWith(['ini_set("memory_limit", "20M"); str_repeat("a", 1 << 28);'])]
    #[TestWith(['exit;'])]
    public function testNothingWaitsForACallerThatHasEnded(string $code): void
    {
        $this->createTestFile('index', self::WAIT . self::WRITE);

        $this->runCaller(<<<'PHP'
            $GLOBALS['connection'] = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), ['REQUEST_METHOD' => 'GET']);
            while (! is_file(dirname($script->realPath, 2) . '/started') && ! $GLOBALS['connection']->isClosed()) {
                $server->select(0.1);
            }
            PHP . $code);

        touch($this->tempDir . '/go');
        $this->assertFileAppears($this->tempDir . '/end');
    }

    protected function createServer(array $phpOptions = []): ServerInterface
    {
        return self::createServerOf(PhpFpmServer::class, $phpOptions);
    }

    /**
     * One that has a single worker, for this test only.
     *
     * @param list<string> $phpOptions
     */
    private function createPool(array $phpOptions = []): PhpFpmPool
    {
        return new PhpFpmPool(self::getExecutable(PhpFpmServer::class), $phpOptions);
    }

    /**
     * @param list<string> $phpOptions
     */
    private function runCaller(string $code, array $phpOptions = []): Process
    {
        return $this->runCallerWith(PhpFpmServer::class, [PhpFpmPool::getShared(self::getExecutable(PhpFpmServer::class))->address], $code, phpOptions: $phpOptions);
    }

    private function getConnectException(ServerInterface $server): ConnectException
    {
        $this->createTestFile('index', '');

        try {
            $this->start($server, new Request('GET', '/'));
        } catch (ConnectException $e) {
            return $e;
        }

        $this->fail('Nothing listens');
    }

    private function waitUntilStarted(ServerInterface $server): void
    {
        for ($end = microtime(true) + 20; ! is_file($this->tempDir . '/started') && microtime(true) < $end;) {
            $server->select(0.01);
            clearstatcache();
        }

        $this->assertFileExists($this->tempDir . '/started');
    }

    private function assertFileAppears(string $file): void
    {
        for ($end = microtime(true) + 20; ! is_file($file) && microtime(true) < $end;) {
            usleep(5000);
            clearstatcache();
        }

        $this->assertFileExists($file);
    }

    private function skipWithoutUnixSocket(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('There is no Unix socket there');
        }
    }

    private static function getFreePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);

        return (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    }
}
