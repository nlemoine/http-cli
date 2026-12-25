<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use BadMethodCallException;
use InvalidArgumentException;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\ChainServer;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\PhpCgiServer;
use n5s\HttpCli\Server\PhpFpmServer;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

final class ChainServerTest extends AbstractServerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestFile('index', '<?php echo PHP_SAPI;');
    }

    public function testTakesTheFirstServerThatIsAvailable(): void
    {
        $unavailable = new BuiltInServer($this->tempDir . '/no-php');
        $phpCgi = self::createServerOf(PhpCgiServer::class);
        $builtIn = new BuiltInServer();

        $this->assertSame('cgi-fcgi', $this->request(new ChainServer([$phpCgi, $builtIn])));
        $this->assertSame('cli-server', $this->request(new ChainServer([$builtIn, $phpCgi])));
        $this->assertSame('cgi-fcgi', $this->request(new ChainServer([$unavailable, new PhpFpmServer('/nowhere'), $phpCgi, $builtIn])));
    }

    public function testUsesAPoolThatRuns(): void
    {
        $server = new ChainServer([self::createServerOf(PhpFpmServer::class), new BuiltInServer()]);

        $this->assertSame('fpm-fcgi', $this->request($server));
    }

    /**
     * The next server would run the scripts as another user, for as long as the application runs.
     */
    public function testWaitsForAPoolThatIsBusy(): void
    {
        $this->createTestFile('index', '<?php if (isset($_GET["wait"])) { touch(dirname(__DIR__) . "/started"); for ($i = 0; $i < 4000 && ! is_file(dirname(__DIR__) . "/go"); $i++) { usleep(5000); clearstatcache(); } } echo PHP_SAPI;');
        $pool = new PhpFpmPool(self::getExecutable(PhpFpmServer::class));
        $server = new PhpFpmServer($pool->address);
        $busy = $this->start($server, new Request('GET', '/?wait'));

        for ($end = microtime(true) + 20; ! is_file($this->tempDir . '/started') && microtime(true) < $end;) {
            $server->select(0.01);
            clearstatcache();
        }

        $chain = new ChainServer([new PhpFpmServer($pool->address), new BuiltInServer()]);
        $waiting = $this->start($chain, new Request('GET', '/'));
        touch($this->tempDir . '/go');
        $this->wait($server, $busy);
        $this->wait($chain, $waiting);

        $this->assertSame('fpm-fcgi', $waiting->getContent());
    }

    /**
     * The same list is for every system, although some servers don't work everywhere.
     */
    public function testWorksOnEverySystem(): void
    {
        $server = new ChainServer([new PhpFpmServer('/nowhere'), new PhpCgiServer($this->tempDir . '/no-php'), new BuiltInServer()]);

        $this->assertSame('cli-server', $this->request($server));
    }

    /**
     * Many hosts disable it, and have a pool.
     */
    public function testWorksWithoutTheRightToStartAProcess(): void
    {
        $output = $this->runCallerWith(PhpFpmServer::class, [PhpFpmPool::getShared(self::getExecutable(PhpFpmServer::class))->address], <<<'PHP'
            $chain = new n5s\HttpCli\Server\ChainServer([new n5s\HttpCli\Server\PhpCgiServer(), new n5s\HttpCli\Server\BuiltInServer(), $server]);
            echo (new n5s\HttpCli\Client($argv[1], server: $chain))->request('GET', '/')->getContent();
            PHP
            , phpOptions: ['-d', 'disable_functions=proc_open'])->getOutput();

        $this->assertSame('fpm-fcgi', $output);
    }

    /**
     * Two requests could get two versions of PHP otherwise, or other sessions.
     */
    public function testKeepsItsChoiceForAllTheClients(): void
    {
        $executable = $this->tempDir . (DIRECTORY_SEPARATOR === '\\' ? '/php.exe' : '/php');
        $server = new ChainServer([new BuiltInServer($executable, ['-d', 'user_agent=first']), new BuiltInServer(phpOptions: ['-d', 'user_agent=second'])]);
        $this->createTestFile('index', '<?php echo ini_get("user_agent");');

        $this->assertSame('second', $this->request($server));

        copy(PHP_BINARY, $executable);
        chmod($executable, 0755);
        $this->assertSame('second', $this->request($server));
        $this->assertSame('second', $this->request($server));
    }

    /**
     * Another server would run a script twice, when the first one has run it before it failed.
     */
    public function testNeverTakesAnotherServerAfterAFailure(): void
    {
        $pool = new PhpFpmPool(self::getExecutable(PhpFpmServer::class));
        $server = new ChainServer([new PhpFpmServer($pool->address), new BuiltInServer()]);
        $this->assertSame('fpm-fcgi', $this->request($server));
        $this->assertTrue($server->isAvailable());

        unset($pool);

        $this->assertFalse($server->isAvailable());
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Could not connect to PHP');
        $this->request($server);
    }

    /**
     * The answer of a server can take a second.
     */
    public function testAsksEachServerOnce(): void
    {
        $first = $this->createMock(ServerInterface::class);
        $first->expects($this->once())->method('checkAvailability')->willThrowException(new ConnectException('No.'));
        $first->expects($this->never())->method('start');
        $second = $this->createMock(ServerInterface::class);
        $second->expects($this->once())->method('checkAvailability');
        $second->expects($this->exactly(2))->method('supportsSession')->willReturn(false);
        $third = $this->createMock(ServerInterface::class);
        $third->expects($this->never())->method('checkAvailability');
        $server = new ChainServer([$first, $second, $third]);

        $this->assertFalse($server->supportsSession());
        $this->assertFalse($server->supportsSession());
    }

    public function testIsAvailableMakesNoChoice(): void
    {
        $isAvailable = true;
        $first = $this->createStub(ServerInterface::class);
        $first->method('checkAvailability')->willReturnCallback(static function () use (&$isAvailable): void {
            $isAvailable || throw new ConnectException('No.');
        });
        $first->method('start')->willThrowException(new ConnectException('It was not available.'));
        $server = new ChainServer([$first, new BuiltInServer()]);
        $this->assertTrue($server->isAvailable());

        $isAvailable = false;

        $this->assertSame('cli-server', $this->request($server));
    }

    /**
     * A server that can take a second to answer would make the start of an application slower.
     */
    public function testAsksNothingBeforeTheFirstRequest(): void
    {
        $first = $this->createMock(ServerInterface::class);
        $first->expects($this->never())->method($this->anything());

        new Client($this->testDocumentRoot, server: $server = new ChainServer([$first]));
        $server->select(0.0);
        $server->stop($this->createStub(Connection::class));
    }

    public function testTellsWhyNoServerIsAvailable(): void
    {
        $executable = $this->tempDir . '/no-php';
        $server = new ChainServer([new PhpFpmServer('127.0.0.1:1'), new BuiltInServer($executable)]);
        $this->assertFalse($server->isAvailable());

        try {
            $this->request($server);
            $this->fail('No server is available');
        } catch (ConnectException $e) {
            $this->assertStringStartsWith("No server is available.\nPhpFpmServer: Could not connect to PHP: ", $e->getMessage());
            $this->assertStringContainsString("\nBuiltInServer: \"" . $executable . '" can not be run', $e->getMessage());
        }
    }

    /**
     * As with any other server: PHP is not needed.
     */
    public function testAnswersWithoutAServerWhenNoScriptRuns(): void
    {
        file_put_contents($this->testDocumentRoot . '/style.css', 'a {}');
        $client = new Client($this->testDocumentRoot, server: new ChainServer([new PhpFpmServer('/nowhere')]), staticFiles: new StaticFiles());

        $this->assertSame('a {}', $client->request('GET', '/style.css')->getContent());
        $this->assertSame(404, $client->request('GET', '/missing.php')->getStatusCode());
        $this->expectException(ConnectException::class);
        $client->request('GET', '/');
    }

    /**
     * A pool can be started later.
     */
    public function testAsksAgainWhenNoServerWasAvailable(): void
    {
        $isAvailable = false;
        $later = $this->createStub(ServerInterface::class);
        $later->method('supportsSession')->willReturn(true);
        $later->method('checkAvailability')->willReturnCallback(static function () use (&$isAvailable): void {
            $isAvailable || throw new ConnectException('No.');
        });
        $server = new ChainServer([$later]);

        try {
            $server->supportsSession();
            $this->fail('No server is available');
        } catch (ConnectException) {
            $isAvailable = true;
        }

        $this->assertTrue($server->supportsSession());
    }

    public function testRunsSeveralRequestsAtTheSameTime(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            touch(dirname(__DIR__) . '/' . $_GET['id']);
            for ($i = 0; $i < 4000 && ! is_file(dirname(__DIR__) . '/' . $_GET['other']); $i++) {
                usleep(5000);
                clearstatcache();
            }
            echo $_GET['id'];
            PHP);
        $server = new ChainServer([new BuiltInServer()]);

        $first = $this->start($server, new Request('GET', '/?id=a&other=b'), maxHostConnections: 2);
        $second = $this->start($server, new Request('GET', '/?id=b&other=a'), maxHostConnections: 2);
        $third = $this->start($server, new Request('GET', '/?id=c&other=a'), maxHostConnections: 2);
        $this->assertNull($third->getStartTime());
        $server->stop($third);
        $this->assertTrue($third->isClosed());
        $this->wait($server, $first, $second);

        $this->assertSame('ab', $first->getContent() . $second->getContent());
    }

    public function testGivesASessionWhenTheChosenServerCan(): void
    {
        $this->createTestFile('index', '<?php session_start(); $_SESSION["b"] = 2;');
        $client = new Client($this->testDocumentRoot, server: new ChainServer([new BuiltInServer($this->tempDir . '/no-php'), new BuiltInServer()]));

        $response = $client->request('GET', '/', RequestOptions::create()->session([
            'a' => 1,
        ])->build());

        $this->assertSame([
            'a' => 1,
            'b' => 2,
        ], $response->getSession());
    }

    public function testRefusesToGiveASessionWhenTheChosenServerCanNot(): void
    {
        $client = new Client($this->testDocumentRoot, server: new ChainServer([self::createServerOf(PhpFpmServer::class), new BuiltInServer()]));
        $this->assertNull($client->request('GET', '/')->getSession());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The server can not give a session to the script');

        $client->request('GET', '/', RequestOptions::create()->session([])->build());
    }

    public function testCanHoldAnotherChain(): void
    {
        $server = new ChainServer([new ChainServer([new BuiltInServer($this->tempDir . '/no-php')]), new ChainServer([new BuiltInServer()])]);

        $this->assertSame('cli-server', $this->request($server));
    }

    /**
     * With its own servers, as a clone of each one: it can also choose another one.
     */
    public function testACloneHasItsOwnServers(): void
    {
        $this->createTestFile('index', '<?php session_start(); echo ini_get("session.save_path");');
        $server = new ChainServer([new BuiltInServer()]);
        $directory = $this->request($server);

        $clone = clone $server;
        $cloneDirectory = $this->request($clone);

        $this->assertNotSame($directory, $cloneDirectory);
        unset($clone);
        $this->assertDirectoryDoesNotExist($cloneDirectory);
        $this->assertDirectoryExists($directory);
    }

    public function testCanNotBeSerialized(): void
    {
        $this->expectException(BadMethodCallException::class);

        serialize(new ChainServer([new BuiltInServer()]));
    }

    /**
     * @param array<mixed> $servers
     */
    #[DataProvider('provideInvalidServers')]
    public function testRefusesAnotherList(array $servers, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new ChainServer($servers);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function provideInvalidServers(): iterable
    {
        yield 'empty' => [[], 'ChainServer needs at least one server.'];
        yield 'name of a class' => [[new BuiltInServer(), PhpCgiServer::class], 'ChainServer needs a list of servers, not one of "string".'];
        yield 'object' => [[new stdClass()], 'ChainServer needs a list of servers, not one of "stdClass".'];
    }

    private function request(ServerInterface $server): string
    {
        return (new Client($this->testDocumentRoot, server: $server))->send(new Request('GET', '/'), new TransferOptions(timeout: 30.0))->getContent();
    }
}
