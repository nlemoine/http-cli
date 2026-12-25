<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use __PHP_Incomplete_Class;
use BadMethodCallException;
use Closure;
use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;

final class BuiltInServerTest extends AbstractProcessServerContractTestCase
{
    protected const string PHP_SAPI = 'cli-server';

    protected const string WORKERS = 'PHP_CLI_SERVER_WORKERS';

    public function testTheOtherRequestsWaitForTheirTurn(): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $server = $this->createServer();
        $connections = array_map(fn (int $n): Connection => $this->start($server, new Request('GET', '/?n=' . $n), maxHostConnections: 3), range(0, 11));

        // The last one moves the others
        $this->wait($server, ...array_reverse($connections));

        $this->assertSame(array_map(strval(...), range(0, 11)), array_map(static fn (Connection $connection): string => $connection->getContent(), $connections));
        $this->assertRanInTurn(3, 12);
    }

    /**
     * Each limit is longer than a request, and shorter than all of them.
     */
    public function testTheTimeoutsDoNotCountTheWait(): void
    {
        $this->createTestFile('index', '<?php usleep(500000); echo "ok";');
        $server = $this->createServer();
        $options = new TransferOptions(timeout: 4.0, idleTimeout: 4.0);
        $connections = array_map(fn (): Connection => $this->start($server, new Request('GET', '/'), $options, 1), range(1, 9));

        $this->assertNotNull($connections[0]->getStartTime());
        $this->assertNull($connections[8]->getStartTime());
        $this->wait($server, ...$connections);

        foreach ($connections as $connection) {
            $this->assertSame('ok', $connection->getContent());
        }
    }

    /**
     * They hold the variables and the session of the script, and there can be many of them.
     */
    public function testTheFilesOfARequestAreWrittenWhenItHasItsTurn(): void
    {
        $this->createTestFile('index', '<?php session_start(); echo $_SESSION["n"], count(glob(dirname(ini_get("upload_tmp_dir")) . "/*/context")), count(glob(dirname(ini_get("upload_tmp_dir")) . "/*", GLOB_ONLYDIR));');
        $server = $this->createServer();
        $connections = array_map(fn (int $n): Connection => $this->start($server, new Request('GET', '/'), new TransferOptions(session: [
            'n' => $n,
        ]), 1), [1, 2, 3]);

        $this->wait($server, ...$connections);

        // No context left, since the script has started, then its own directory and the one of the sessions of PHP
        $this->assertSame(['102', '202', '302'], array_map(static fn (Connection $connection): string => $connection->getContent(), $connections));
    }

    public function testARequestThatReachesItsTimeoutGivesItsPlace(): void
    {
        $this->createTestFile('index', '<?php if (isset($_GET["slow"])) { sleep(30); } echo "ok";');
        $server = $this->createServer();
        $slow = $this->start($server, new Request('GET', '/?slow'), new TransferOptions(timeout: 0.5), 1);
        $connection = $this->start($server, new Request('GET', '/'), maxHostConnections: 1);

        $this->wait($server, $connection);

        $this->assertTimeout($slow, isIdle: false);
        $this->assertSame('ok', $connection->getContent());
    }

    /**
     * It would wait forever: its own request goes on only when it returns.
     */
    #[DataProvider('provideCallbacks')]
    public function testACallbackCanWaitForAnotherRequestWhateverTheLimit(Closure $createOptions): void
    {
        $this->createTestFile('index', '<?php echo $_GET["n"];');
        $server = $this->createServer();
        $waiting = $inner = null;
        $connection = $this->start($server, new Request('GET', '/?n=1'), $createOptions(function () use ($server, &$inner): void {
            $inner = $this->start($server, new Request('GET', '/?n=3'), maxHostConnections: 1);

            for ($end = microtime(true) + 20; ! $inner->isClosed() && microtime(true) < $end;) {
                $server->select(1.0);
            }

            $server->stop($inner);
        }), 1);
        $waiting = $this->start($server, new Request('GET', '/?n=2'), maxHostConnections: 1);

        $this->wait($server, $connection);

        // In their order: the one of the callback is the last
        $this->assertTrue($waiting->isClosed());
        $this->assertSame('2', $waiting->getContent());
        $this->assertSame('3', $inner?->getContent());
        $this->assertSame(200, $connection->getStatusCode());
    }

    public function testStopsARequestThatWaits(): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $server = $this->createServer();
        $connections = array_map(fn (string $n): Connection => $this->start($server, new Request('GET', '/?n=' . $n), maxHostConnections: 1), ['0', 'stopped', '1']);

        $server->stop($connections[1]);

        $this->assertTrue($connections[1]->isClosed());
        $this->wait($server, ...$connections);
        $this->assertRanInTurn(1, 2);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The request was canceled.');
        $connections[1]->getContent();
    }

    /**
     * The place is free, but not for the last one.
     */
    public function testARequestDoesNotTakeTheTurnOfAnother(): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $server = $this->createServer();
        $stopped = $this->start($server, new Request('GET', '/?n=stopped'), maxHostConnections: 1);
        $first = $this->start($server, new Request('GET', '/?n=0'), maxHostConnections: 1);
        $server->stop($stopped);
        $second = $this->start($server, new Request('GET', '/?n=1'), maxHostConnections: 1);

        $this->assertNull($second->getStartTime());
        $this->wait($server, $second, $first);

        $this->assertRanInTurn(1, 2);
    }

    /**
     * Neither here nor for the others.
     */
    public function testAnErrorOfARequestThatHasWaitedComesWithItsResponse(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not rename the current directory of a process');
        }

        $this->createTestFile('index', '<?php touch(dirname(__DIR__) . "/started"); while (! file_exists(dirname(__DIR__) . "/renamed")) { usleep(1000); clearstatcache(); } echo "ok";');
        $server = $this->createServer();
        $connections = array_map(fn (): Connection => $this->start($server, new Request('GET', '/'), maxHostConnections: 1), range(1, 3));
        while (! is_file($this->tempDir . '/started') && ! $connections[0]->isClosed()) {
            $server->select(0.1);
        }
        // PHP needs it to start
        rename($this->testDocumentRoot, $this->tempDir . '/renamed');

        $this->wait($server, ...$connections);

        rename($this->tempDir . '/renamed', $this->testDocumentRoot);
        touch($this->tempDir . '/renamed');
        $this->assertSame('ok', $connections[0]->getContent());
        $this->assertSame('ok', $this->send($server, new Request('GET', '/'))->getContent());
        foreach ([1, 2] as $i) {
            try {
                $connections[$i]->getContent();
                $this->fail('PHP can not start');
            } catch (ConnectException $e) {
                $this->assertStringStartsWith('Could not start PHP: ', $e->getMessage());
            }
        }
    }

    /**
     * It would take the time of the processor for nothing.
     */
    public function testARequestThatWaitsForItsTurnIsNotLookedAtMoreOften(): void
    {
        $this->createTestFile('index', '<?php if (isset($_GET["first"])) { sleep(2); } echo "ok";');
        $server = $this->createServer();
        $first = $this->start($server, new Request('GET', '/?first'), maxHostConnections: 1);
        $other = $this->start($server, new Request('GET', '/'), maxHostConnections: 1);
        while ($first->getSocket() === null && ! $first->isClosed()) {
            $server->select(1.0);
        }

        for ($count = 0; ! $first->isClosed(); $count++) {
            $server->select(1.0);
        }

        // Every 10 ms for two seconds, not every millisecond
        $this->assertLessThan(600, $count);
        $server->stop($other);
    }

    public function testStartAndSelectDoNotWaitForTheScript(): void
    {
        $this->createTestFile('index', '<?php while (! file_exists(dirname(__DIR__) . "/go")) { usleep(1000); } echo "ok";');
        $server = $this->createServer();

        $connection = $this->start($server, new Request('GET', '/'));
        for ($i = 0; $i < 20; $i++) {
            $server->select(0.0);
        }

        $this->assertFalse($connection->isClosed());
        touch($this->tempDir . '/go');
        $this->wait($server, $connection);
        $this->assertSame('ok', $connection->getContent());
    }

    public function testStopsAScriptThatReachesTheIdleTimeout(): void
    {
        // Longer than the limit, but never silent for so long
        $this->createTestFile('index', <<<'PHP'
            <?php
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            for ($i = 0; $i < 6; $i++) {
                echo $i;
                flush();
                usleep(200000);
            }
            PHP . ' if (isset($_GET["silent"])) { ' . self::REMEMBER . ' sleep(30); }');
        $server = $this->createServer();
        $options = new TransferOptions(idleTimeout: 1.0);

        $this->assertSame('012345', $this->send($server, new Request('GET', '/'), $options)->getContent());

        $connection = $this->send($server, new Request('GET', '/?silent'), $options);

        $this->assertNothingIsLeft();
        $this->assertTimeout($connection, isIdle: true);
    }

    public function testGivesUpARequestBeforePhpIsStarted(): void
    {
        $this->createTestFile('index', '<?php touch(dirname(__DIR__) . "/run");');
        $server = $this->createServer();
        $connection = $this->start($server, new Request('GET', '/'));

        $server->stop($connection);

        $this->assertTrue($connection->isClosed());
        $server->select(0.0);
        $this->assertFileDoesNotExist($this->tempDir . '/run');
    }

    /**
     * @param Closure(Closure): TransferOptions $createOptions
     */
    #[DataProvider('provideCallbacks')]
    public function testACallbackThatThrowsStopsTheRequest(Closure $createOptions): void
    {
        $this->createTestFile('index', '<?php if (! isset($_GET["end"])) { ' . self::REMEMBER . ' } echo str_repeat("a", 10000); flush(); if (! isset($_GET["end"])) { sleep(30); }');
        $exception = new RuntimeException('callback');
        $options = $createOptions(static function () use ($exception): never {
            throw $exception;
        });
        $server = $this->createServer();
        $other = $this->start($server, new Request('GET', '/?end'));

        $connection = $this->send($server, new Request('GET', '/'), $options);

        $this->assertNothingIsLeft();
        $this->wait($server, $other);
        $this->assertSame(200, $other->getStatusCode());
        $this->expectExceptionObject($exception);
        $connection->getStatusCode();
    }

    /**
     * @return iterable<string, array{Closure(Closure): TransferOptions}>
     */
    public static function provideCallbacks(): iterable
    {
        yield 'onHeaders' => [
            static fn (Closure $callback): TransferOptions => new TransferOptions(onHeaders: $callback),
        ];
        yield 'onBody' => [
            static fn (Closure $callback): TransferOptions => new TransferOptions(onBody: $callback),
        ];
    }

    public function testACallbackCanSendAnotherRequest(): void
    {
        $this->createTestFile('index', '<?php echo $_GET["n"];');
        $server = $this->createServer();
        $contents = [];

        $this->send($server, new Request('GET', '/?n=1'), new TransferOptions(onBody: function (string $data) use ($server, &$contents): void {
            $contents[] = $data;
            $contents[] = $this->send($server, new Request('GET', '/?n=2'))->getContent();
        }));

        $this->assertSame(['1', '2'], $contents);
    }

    public function testACallbackCanGiveUpItsRequest(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' echo "body";');
        $server = $this->createServer();
        $connection = null;
        $received = '';

        $connection = $this->start($server, new Request('GET', '/'), new TransferOptions(
            onHeaders: static function () use ($server, &$connection): void {
                self::assertInstanceOf(Connection::class, $connection);
                $server->stop($connection);
            },
            onBody: static function (string $data) use (&$received): void {
                $received .= $data;
            },
        ));
        $this->wait($server, $connection);

        $this->assertSame('', $received);
        $this->assertNothingIsLeft();
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The request was canceled.');
        $connection->getContent();
    }

    public function testAnExceptionOfACallbackThatGivesUpItsRequestIsNotLost(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $server = $this->createServer();
        $exception = new RuntimeException('callback');
        $connection = null;
        $connection = $this->start($server, new Request('GET', '/'), new TransferOptions(onBody: static function () use ($server, $exception, &$connection): never {
            self::assertInstanceOf(Connection::class, $connection);
            $server->stop($connection);

            throw $exception;
        }));
        $this->wait($server, $connection);

        $this->expectExceptionObject($exception);
        $connection->getContent();
    }

    /**
     * The socket of the other request is closed while the server moves this one.
     */
    #[TestWith(['stop'])]
    #[TestWith(['wait'])]
    public function testACallbackCanEndAnotherRequest(string $end): void
    {
        $this->createTestFile('index', '<?php echo "a"; flush(); usleep((int) $_GET["time"]); echo "b";');
        $server = $this->createServer();
        $other = $this->start($server, new Request('GET', '/?time=300000'));
        while (! $other->isStarted() && ! $other->isClosed()) {
            $server->select(0.01);
        }
        $connection = $this->start($server, new Request('GET', '/?time=100000'), new TransferOptions(onHeaders: function () use ($server, $other, $end): void {
            $end === 'stop' ? $server->stop($other) : $this->wait($server, $other);
        }));

        $this->wait($server, $connection);

        $this->assertSame('ab', $connection->getContent());
        $this->assertTrue($other->isClosed());
    }

    /**
     * See the test of the router: PHP needs more than ten seconds.
     */
    public function testRefusesAResponseThatPhpHasGivenUp(): void
    {
        $this->createTestFile('index', '<?php echo "start"; touch(ini_get("upload_tmp_dir") . "/aborted");');

        $connection = $this->send($this->createServer(), new Request('GET', '/'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('PHP gave up the response, which nobody read for too long.');
        $connection->getContent();
    }

    public function testTheErrorOutputHasNothingOfTheServer(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            file_put_contents('php://stderr', 'no line feed');
            file_put_contents('php://stdout', "standard output\n");
            error_log('logged');
            echo 'ok';
            PHP);

        $connection = $this->send($this->createServer(['-d', 'log_errors=1', '-d', 'error_log=']), new Request('GET', '/'));

        $this->assertSame('ok', $connection->getContent());
        $this->assertMatchesRegularExpression('/^no line feed\[[^]]+] logged\R$/D', $connection->getErrorOutput());
    }

    public function testACloneIsAnotherServerWithTheSameParameters(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            for ($i = 0; isset($_GET['wait']) && $i < 1000 && ! is_file(dirname(__DIR__) . '/done'); $i++) {
                usleep(10000);
            }
            session_start();
            echo ini_get('memory_limit'), getenv('A'), ' ', ini_get('session.save_path');
            PHP);
        $server = $this->createServer(['-d', 'memory_limit=99M'], [
            'A' => 'a',
        ]);
        $connection = $this->start($server, new Request('GET', '/?wait'));

        $clone = clone $server;
        [$parameters, $directory] = explode(' ', $this->send($clone, new Request('GET', '/'))->getContent(), 2);
        unset($clone);
        touch($this->tempDir . '/done');
        $this->wait($server, $connection);
        [$originalParameters, $originalDirectory] = explode(' ', $connection->getContent(), 2);

        $this->assertSame(['99Ma', '99Ma'], [$originalParameters, $parameters]);
        $this->assertNotSame($originalDirectory, $directory);
        $this->assertDirectoryDoesNotExist($directory);
        $this->assertDirectoryExists($originalDirectory);
    }

    /**
     * The copy would remove the files of the original.
     */
    public function testCanNotBeSerialized(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot serialize ' . BuiltInServer::class);

        serialize($this->createServer());
    }

    public function testCanNotBeUnserialized(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot unserialize ' . BuiltInServer::class);

        unserialize(sprintf('O:%d:"%s":0:{}', strlen(BuiltInServer::class), BuiltInServer::class));
    }

    public function testThePrivateDirectoryIsRemovedWithTheServer(): void
    {
        $this->createTestFile('index', '<?php session_start(); echo json_encode([ini_get("session.save_path"), ini_get("session.save_handler")]);');
        $server = $this->createServer();
        [$directory, $handler] = json_decode($this->send($server, new Request('GET', '/'))->getContent(), true);

        $this->assertSame('files', $handler);
        $this->assertCount(1, glob($directory . '/sess_*') ?: []);
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0700, fileperms($directory) & 0777);
            $this->assertSame(0700, fileperms(dirname($directory)) & 0777);
        }

        // What a script leaves there is removed too, but not what a link leads to
        mkdir($this->tempDir . '/kept');
        touch($this->tempDir . '/kept/file');
        mkdir($directory . '/folder');
        touch($directory . '/folder/file');
        if (DIRECTORY_SEPARATOR === '/') {
            symlink($this->tempDir . '/kept', $directory . '/link');
        }
        unset($server);

        $this->assertDirectoryDoesNotExist(dirname($directory));
        $this->assertFileExists($this->tempDir . '/kept/file');
    }

    /**
     * A system can clean its temporary files, and the process that has made the directory removes it when it ends.
     */
    public function testThePrivateDirectoryIsCreatedAgain(): void
    {
        $this->createTestFile('index', '<?php echo dirname(ini_get("session.save_path"));');
        $server = $this->createServer();
        $directory = $this->send($server, new Request('GET', '/'))->getContent();
        rmdir($directory . '/sessions');
        rmdir($directory);

        $newDirectory = $this->send($server, new Request('GET', '/'))->getContent();

        $this->assertDirectoryExists($newDirectory . '/sessions');
        unset($server);
        $this->assertDirectoryDoesNotExist($newDirectory);
    }

    public function testTheCallerCanChooseWhereTheSessionsGo(): void
    {
        mkdir($this->tempDir . '/sessions');
        $this->createTestFile('index', '<?php session_start(); $_SESSION["a"] = 1;');

        $this->send($this->createServer(['-d', 'session.save_path="' . $this->tempDir . '/sessions"']), new Request('GET', '/'))->getStatusCode();

        $this->assertCount(1, glob($this->tempDir . '/sessions/sess_*') ?: []);
    }

    public function testTheScriptGetsTheObjectsOfASessionAndGivesNone(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            spl_autoload_register(static function (string $class): void {
                eval('namespace n5s\HttpCli\DocumentRoot; class Script { public string $scriptName = ""; }');
            });
            session_start();
            echo get_class($_SESSION['script']), ' ', $_SESSION['script']->scriptName;
            $_SESSION['object'] = (object) ['a' => 1];
            PHP);

        $connection = $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(session: [
            'script' => new Script('/a.php', '/a.php'),
        ]));

        $this->assertSame(Script::class . ' /a.php', $connection->getContent());
        $session = $connection->getSession() ?? [];
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $session['script']);
        $this->assertInstanceOf(stdClass::class, $session['object']);
    }

    #[TestWith(['""'])]
    #[TestWith(['"a:1:{"'])]
    #[TestWith(['serialize("text")'])]
    public function testASessionThatCanNotBeReadIsEmpty(string $data): void
    {
        $this->createTestFile('index', '<?php foreach (glob(ini_get("upload_tmp_dir") . "/*") as $file) { file_put_contents($file, ' . $data . '); } echo "ok";');

        $connection = $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(session: [
            'a' => 1,
        ]));

        $this->assertSame([200, 'ok', []], [$connection->getStatusCode(), $connection->getContent(), $connection->getSession()]);
    }

    public function testRefusesASessionThatCanNotBeSent(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Serialization of 'Closure' is not allowed");

        $this->start($this->createServer(), new Request('GET', '/'), new TransferOptions(session: [
            'a' => static fn (): int => 1,
        ]));
    }

    public function testRefusesAnEmptyExecutable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The PHP executable must not be empty.');

        new BuiltInServer('');
    }

    /**
     * session_cache_limiter() and getlastmod() take the date of the file that php -S chose, never the one of the script.
     */
    public function testTheDateOfTheScriptIsNotKnown(): void
    {
        $this->createTestFile('index', '');
        $this->createTestFile('page', '<?php session_cache_limiter("public"); session_start();');
        touch($this->testDocumentRoot . '/index.php', 1_000_000_000);
        touch($this->testDocumentRoot . '/page.php', 1_100_000_000);

        $connection = $this->send($this->createServer(), new Request('GET', '/page.php'));

        $this->assertSame(
            PHP_VERSION_ID < 80400 ? [] : ['Last-Modified: Sun, 09 Sep 2001 01:46:40 GMT'],
            array_values(preg_grep('/^Last-Modified:/', $connection->getHeaders()) ?: []),
        );
    }

    #[TestWith(['getenv'])]
    #[TestWith(['putenv'])]
    #[TestWith(['posix_kill'])]
    #[TestWith(['getmypid'])]
    public function testWorksWithoutAFunctionThatAHostDisables(string $function): void
    {
        $this->createTestFile('index', '<?php echo "ok"; ' . ($function === 'getmypid' ? '' : self::REMEMBER));

        $connection = $this->send($this->createServer(['-d', 'disable_functions=' . $function]), new Request('GET', '/'), new TransferOptions(session: []));

        $this->assertSame('ok', $connection->getContent());
        $this->assertSame('', $connection->getErrorOutput());
        if ($function !== 'getmypid') {
            $this->assertNothingIsLeft();
        }
    }

    public function testTheCallerWorksWithoutAFunctionThatAHostDisables(): void
    {
        $this->createTestFile('index', '<?php echo ini_get("upload_tmp_dir");');

        $directory = $this->runCaller(<<<'PHP'
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent();
            PHP
            , phpOptions: ['-d', 'disable_functions=getmypid'])->getOutput();

        $this->assertStringContainsString('n5s-http-cli-', $directory);
        $this->assertDirectoryDoesNotExist(dirname($directory));
    }

    /**
     * As in a container that has none.
     */
    #[RequiresPhpExtension('posix')]
    public function testWorksWithoutAShellToWatchPhp(): void
    {
        $this->createTestFile('index', '<?php echo posix_getppid();');
        $code = '$connection = $server->start(new n5s\HttpCli\Request\Request("GET", "/"), $script, dirname($script->realPath), []); while (! $connection->isClosed()) { $server->select(1.0); } echo getmypid() === (int) $connection->getContent() ? "alone" : "watched";';

        $this->assertSame('watched', $this->runCaller($code)->getOutput());
        $this->assertSame('alone', $this->runCaller($code, [], ['-d', 'open_basedir=' . implode(PATH_SEPARATOR, [dirname(__DIR__, 2), realpath(sys_get_temp_dir()), '/dev/null'])])->getOutput());
    }

    public function testFailsWithoutATemporaryDirectory(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $directory = $this->tempDir . '/missing';

        $output = $this->runCaller(<<<'PHP'
            try {
                $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            } catch (n5s\HttpCli\Exception\TransportException $e) {
                echo $e->getMessage();
            }
            PHP
            , phpOptions: ['-d', 'sys_temp_dir="' . addcslashes($directory, '"\\$') . '"'])->getOutput();

        $this->assertStringStartsWith('Could not create the directory "' . $directory, $output);
    }

    /**
     * The variable is the first place where symfony/process looks for PHP.
     */
    public function testFindsPhpWhenItIsNeeded(): void
    {
        $this->createTestFile('index', '<?php echo PHP_BINARY;');
        $value = getenv('PHP_BINARY');
        $server = new BuiltInServer();

        try {
            putenv('PHP_BINARY=' . $this->tempDir . '/no-php');

            try {
                $this->start($server, new Request('GET', '/'));
                $this->fail('There is no PHP');
            } catch (ConnectException $e) {
                $this->assertSame('Could not find the PHP binary.', $e->getMessage());
            }

            putenv('PHP_BINARY=' . PHP_BINARY);
            $this->assertSame(PHP_BINARY, $this->send($server, new Request('GET', '/'))->getContent());
        } finally {
            putenv($value === false ? 'PHP_BINARY' : 'PHP_BINARY=' . $value);
        }
    }

    public function testFailsWhenPhpEndsBeforeItListens(): void
    {
        $this->createTestFile('index', '<?php file_put_contents("php://stderr", "reason"); exit(3);');

        // PHP runs the file as a program, and gives it the options of the server
        $connection = $this->send($this->createServer(['-f', $this->testDocumentRoot . '/index.php', '--']), new Request('GET', '/'));

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('PHP ended before it could receive the request: reason');
        $connection->getStatusCode();
    }

    /**
     * Windows drops what it has received when the server closes the connection without reading the whole body.
     */
    #[TestWith([''])]
    #[TestWith(["HTTP/1.1 413 Content Too Large\r\nContent-Length: 636\r\n\r\n"])]
    public function testAnErrorOfTheServerThatIsLostOnTheWay(string $received): void
    {
        // Run as a program, instead of the server
        $this->createTestFile('index', '<?php $response = ' . var_export($received, true) . ';' . <<<'PHP'

            $server = stream_socket_server('tcp://127.0.0.1:0');
            fwrite(STDERR, sprintf("[Thu Dec 24 10:40:20 2026] PHP 8.6.1 Development Server (http://%s) started\n", stream_socket_get_name($server, false)));
            $client = stream_socket_accept($server, 20);
            $address = stream_socket_get_name($client, true);
            fwrite(STDERR, "[Thu Dec 24 10:40:20 2026] {$address} Accepted\n");
            fread($client, 65536);
            fwrite($client, $response);
            fwrite(STDERR, "[Thu Dec 24 10:40:20 2026] {$address} [413]: POST /index.php - No error\n");
            fwrite(STDERR, "[Thu Dec 24 10:40:20 2026] {$address} Closing\n");
            PHP);

        $connection = $this->send($this->createServer(['-f', $this->testDocumentRoot . '/index.php', '--']), new Request('GET', '/'));

        $this->assertSame(413, $connection->getStatusCode());
        $this->assertSame('', $connection->getContent());
        $this->assertSame('', $connection->getErrorOutput());
    }

    public function testTheTimeoutCountsTheStartOfPhp(): void
    {
        $this->createTestFile('index', '<?php sleep(30);');

        $connection = $this->send($this->createServer(['-f', $this->testDocumentRoot . '/index.php', '--']), new Request('GET', '/'), new TransferOptions(timeout: 0.5));

        $this->assertTimeout($connection, isIdle: false);
    }

    public function testRefusesWhatTheServerWouldNotReadBeforeItStarts(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');

        $this->expectException(InvalidArgumentException::class);

        $this->start($this->createServer(), new Request('GET', '/', [['X-A', str_repeat('a', 100_000)]]));
    }

    public function testRefusesAtOnceARequestThatWouldWait(): void
    {
        $this->createTestFile('index', '<?php echo "ok";');
        $server = $this->createServer();
        $connection = $this->start($server, new Request('GET', '/'), maxHostConnections: 1);

        try {
            $this->start($server, new Request('GET', '/', [['X-A', str_repeat('a', 100_000)]]), maxHostConnections: 1);
            $this->fail('PHP would refuse the request');
        } catch (InvalidArgumentException) {
            $this->wait($server, $connection);
        }

        $this->assertSame('ok', $connection->getContent());
    }

    public function testALongUrl(): void
    {
        $this->createTestFile('index', '<?php echo md5($_GET["a"]), " ", md5($_SERVER["REQUEST_URI"]), " ", md5($_SERVER["QUERY_STRING"]);');
        $query = 'a=' . str_repeat('b', 70_000);

        $connection = $this->send($this->createServer(), new Request('GET', '/?' . $query));

        $this->assertSame(md5(substr($query, 2)) . ' ' . md5('/?' . $query) . ' ' . md5($query), $connection->getContent());
    }

    public function testALongPath(): void
    {
        $this->createTestFile('index', '<?php echo md5($_SERVER["REQUEST_URI"]);');
        // The server closes the connection above 16 KB with PHP 8.3, and before 8.4.29, 8.5.14 and 8.6.1
        $path = '/' . str_repeat('b', 15_000);

        $this->assertSame(md5($path), $this->send($this->createServer(), new Request('GET', $path))->getContent());
    }

    /**
     * More than what a command or its environment can hold.
     */
    public function testLargeServerParams(): void
    {
        $path = $this->createTestFile('index', '<?php echo md5($_SERVER["A"]);');
        $server = $this->createServer();
        $value = str_repeat("a'\"\\\0\n%é", 200_000);

        $connection = $server->start(new Request('GET', '/'), new Script((string) realpath($path), '/index.php'), $this->testDocumentRoot, [
            'A' => $value,
        ]);
        $this->wait($server, $connection);

        $this->assertSame(md5($value), $connection->getContent());
    }

    /**
     * PHP reads the path of the private directory as a value of an ini file.
     */
    #[TestWith(['a b (c) ~1 ; # = ! & | ^ ${HOME} $HOME \'quoted\''])]
    #[TestWith(['"double" \\ back\\slash\\'])]
    public function testTheTemporaryDirectoryIsOnlyAPath(string $name): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            // The last two are for symfony/process, which has a file there and gives its path to a shell
            $name = trim(str_replace(['"', '\\', '|', '!', '^'], '', $name));
        }
        mkdir($directory = $this->tempDir . '/' . $name);
        $this->createTestFile('index', '<?php $isStarted = session_start(); echo json_encode([dirname(ini_get("upload_tmp_dir"), 2), $isStarted, count(glob(dirname(__DIR__) . "/*/n5s*/sessions/sess_*")), is_uploaded_file($_FILES["file"]["tmp_name"])]);');

        $output = $this->runCaller(
            <<<'PHP'
            $connection = $server->start(
                new n5s\HttpCli\Request\Request('POST', '/', [['Content-Type', 'multipart/form-data; boundary=B']], "--B\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\n\r\ncontents\r\n--B--\r\n"),
                $script,
                dirname($script->realPath),
                [],
            );
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent();
            PHP
            ,
            [
                'TMPDIR' => $directory,
                'TMP' => $directory,
                'TEMP' => $directory,
            ],
        )->getOutput();

        $this->assertSame([realpath($directory), true, 1, true], json_decode($output, true), $output);
        $this->assertSame([], glob($directory . '/n5s*') ?: []);
    }

    public function testARequestThatWaitsLeavesNothingWhenTheCallerEnds(): void
    {
        $this->createTestFile('index', '<?php if (isset($_GET["waits"])) { touch(dirname(__DIR__) . "/run"); } ' . self::REMEMBER . ' sleep(30);');

        $output = $this->runCaller(<<<'PHP'
            $connections = [];
            foreach (['/', '/?waits'] as $url) {
                $connections[] = $server->start(new n5s\HttpCli\Request\Request('GET', $url), $script, dirname($script->realPath), [], new n5s\HttpCli\Request\TransferOptions(session: []), 1);
            }
            while (! is_file(dirname($script->realPath, 2) . '/directory') && ! $connections[0]->isClosed()) {
                $server->select(0.1);
            }
            unset($server);
            gc_collect_cycles();
            echo json_encode([$connections[0]->isClosed(), $connections[1]->isClosed()]);
            PHP)->getOutput();

        $this->assertSame('[true,true]', $output);
        $this->assertNothingIsLeft();
        $this->assertDirectoryDoesNotExist(dirname((string) file_get_contents($this->tempDir . '/directory')));
        $this->assertFileDoesNotExist($this->tempDir . '/run');
    }

    /**
     * The server stops PHP after all of them, whoever comes first.
     */
    public function testAShutdownFunctionCanWaitForItsRequest(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' usleep(200000); echo "ok";');

        $output = $this->runCaller(<<<'PHP'
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
            register_shutdown_function(static function () use ($server, $connection): void {
                while (! $connection->isClosed()) {
                    $server->select(1.0);
                }
                echo $connection->getContent();
            });
            PHP)->getOutput();

        $this->assertSame('ok', $output);
        $this->assertNothingIsLeft();
    }

    /**
     * The shutdown functions and the destructor of the server have run before.
     */
    public function testNothingIsLeftByARequestOfADestructor(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' echo "ok";');

        $output = $this->runCaller(<<<'PHP'
            // With two references, PHP calls its destructor after the one of the server, which is older
            $first = $second = new class($server, $script) {
                public function __construct(private $server, private $script)
                {
                    $this->send();
                }
                public function __destruct()
                {
                    $this->send();
                }
                private function send()
                {
                    $connection = $this->server->start(new n5s\HttpCli\Request\Request('GET', '/'), $this->script, dirname($this->script->realPath), []);
                    while (! $connection->isClosed()) {
                        $this->server->select(1.0);
                    }
                    echo $connection->getContent();
                }
            };
            PHP)->getOutput();

        $this->assertSame('okok', $output);
        $this->assertNothingIsLeft();
        $this->assertDirectoryDoesNotExist(dirname((string) file_get_contents($this->tempDir . '/directory')));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheCallerRemovesNothing(): void
    {
        $this->createTestFile('index', '<?php echo ini_get("session.save_path");');

        $output = $this->runCaller(<<<'PHP'
            $send = static function () use ($server, $script): string {
                $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
                while (! $connection->isClosed()) {
                    $server->select(1.0);
                }
                return $connection->getContent();
            };
            $directory = $send();
            $id = pcntl_fork();
            if ($id === 0) {
                exit;
            }
            pcntl_waitpid($id, $status);
            echo is_dir($directory) ? 'kept' : 'removed';
            PHP)->getOutput();

        $this->assertSame('kept', $output);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheCallerDoesNotStopItsRequests(): void
    {
        $this->createTestFile('index', '<?php session_start(); $_SESSION["a"] = 1; touch(dirname(__DIR__) . "/started"); usleep(300000); echo "ok";');

        $output = $this->runCaller(<<<'PHP'
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), [], new n5s\HttpCli\Request\TransferOptions(session: []));
            while (! is_file(dirname($script->realPath, 2) . '/started') && ! $connection->isClosed()) {
                $server->select(0.1);
            }
            $id = pcntl_fork();
            if ($id === 0) {
                $server->stop($connection);
                exit;
            }
            pcntl_waitpid($id, $status);
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            echo $connection->getContent(), json_encode($connection->getSession());
            PHP)->getOutput();

        $this->assertSame('ok{"a":1}', $output);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheCallerLeavesItsRequestsWhenItSendsItsOwn(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            if (isset($_GET['copy'])) {
                exit('copy');
            }
            session_start();
            $_SESSION['a'] = 1;
            touch(dirname(__DIR__) . '/started');
            for ($i = 0; $i < 1000 && ! is_file(dirname(__DIR__) . '/done'); $i++) {
                usleep(10000);
            }
            echo is_dir(ini_get('upload_tmp_dir')) ? 'ok' : 'removed';
            PHP);

        $output = $this->runCaller(<<<'PHP'
            $wait = static function ($connection) use ($server): string {
                try {
                    while (! $connection->isClosed()) {
                        $server->select(1.0);
                    }
                    return $connection->getContent() . ' ' . json_encode($connection->getSession()) . "\n";
                } catch (n5s\HttpCli\Exception\TransportException $e) {
                    return $e->getMessage() . "\n";
                }
            };
            $directory = dirname($script->realPath, 2);
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), [], new n5s\HttpCli\Request\TransferOptions(session: []));
            while (! is_file($directory . '/started') && ! $connection->isClosed()) {
                $server->select(0.1);
            }
            $id = pcntl_fork();
            if ($id === 0) {
                echo $wait($server->start(new n5s\HttpCli\Request\Request('GET', '/?copy'), $script, dirname($script->realPath), []));
                echo $wait($connection);
                touch($directory . '/done');
                exit;
            }
            pcntl_waitpid($id, $status);
            echo $wait($connection);
            PHP)->getOutput();

        $this->assertSame("copy null\nThe request belongs to the process that has started it.\nok {\"a\":1}\n", $output);
    }

    /**
     * The script would run twice.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheCallerDoesNotStartTheRequestsThatWait(): void
    {
        $this->createTestFile('index', self::LOG_TURN);

        $output = $this->runCaller(<<<'PHP'
            $start = static fn (int $n) => $server->start(new n5s\HttpCli\Request\Request('GET', '/?n=' . $n), $script, dirname($script->realPath), [], maxHostConnections: 1);
            $wait = static function ($connection) use ($server): string {
                try {
                    while (! $connection->isClosed()) {
                        $server->select(1.0);
                    }
                    return $connection->getContent() . "\n";
                } catch (n5s\HttpCli\Exception\TransportException $e) {
                    return $e->getMessage() . "\n";
                }
            };
            $connections = [$start(0), $start(1)];
            $id = pcntl_fork();
            if ($id === 0) {
                echo $wait($connections[1]), json_encode($connections[1]->getStartTime()), "\n", $wait($start(2));
                exit;
            }
            pcntl_waitpid($id, $status);
            echo $wait($connections[1]);
            PHP)->getOutput();

        $this->assertSame("The request belongs to the process that has started it.\nnull\n2\n1\n", $output);
        $log = file($this->tempDir . '/log', FILE_IGNORE_NEW_LINES) ?: [];
        sort($log);
        $this->assertSame(['end 0', 'end 1', 'end 2', 'start 0', 'start 1', 'start 2'], $log);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheCallerStopsTheRequestsItHasStarted(): void
    {
        $this->createTestFile('index', '<?php if (isset($_GET["first"])) { exit; } ' . self::REMEMBER . ' sleep(30);');

        $this->runCaller(<<<'PHP'
            // The directory is the one of this process, not of the copy
            $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/?first'), $script, dirname($script->realPath), []);
            while (! $connection->isClosed()) {
                $server->select(1.0);
            }
            $id = pcntl_fork();
            if ($id === 0) {
                $GLOBALS['connection'] = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
                while (! is_file(dirname($script->realPath, 2) . '/directory') && ! $GLOBALS['connection']->isClosed()) {
                    $server->select(0.1);
                }
                exit;
            }
            pcntl_waitpid($id, $status);
            PHP);

        $this->assertNothingIsLeft();
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheScriptChangesNothing(): void
    {
        // Killed: with exit, the copy would send its own response first, as with any server
        $this->createTestFile('index', <<<'PHP'
            <?php
            session_start();
            $id = pcntl_fork();
            if ($id === 0) {
                $_SESSION['a'] = 'copy';
                session_write_close();
                posix_kill(getmypid(), SIGKILL);
            }
            pcntl_waitpid($id, $status);
            $_SESSION['a'] = 'script';
            echo 'script';
            PHP);

        $connection = $this->send($this->createServer(), new Request('GET', '/'), new TransferOptions(timeout: 20, session: []));

        $this->assertSame('script', $connection->getContent());
        $this->assertSame([
            'a' => 'script',
        ], $connection->getSession());
    }

    protected function createServer(array $phpOptions = [], array $env = []): ServerInterface
    {
        return self::createServerOf(BuiltInServer::class, $phpOptions, $env);
    }
}
