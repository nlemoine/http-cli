<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use LogicException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\AbstractServer;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\Connection\HttpConnection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Throwable;

final class AbstractServerTest extends TestCase
{
    /**
     * Whoever waits for the request would do it for ever: it has no limit any more once the server has forgotten it.
     */
    public function testARequestEndsWhenItsPhpCanNotBeTakenBack(): void
    {
        $server = $this->createServer();
        $connection = $this->start($server);

        $server->select(0.0);

        $this->assertTrue($connection->isClosed());
        $this->expectExceptionObject(new LogicException('release'));
        $connection->getContent();
    }

    /**
     * The handler of a signal can throw at any time, to stop the calling process.
     */
    #[TestWith([true, 'transfer'])]
    #[TestWith([false, 'The request was canceled.'])]
    public function testWhatIsThrownWhileAFailedRequestEndsIsNotLost(bool $isTransferFailing, string $failure): void
    {
        $server = $this->createServer($isTransferFailing);
        $connection = $this->start($server);

        try {
            $isTransferFailing ? $server->select(0.0) : $server->stop($connection);
            $this->fail('The exception is lost.');
        } catch (LogicException $e) {
            $this->assertSame('release', $e->getMessage());
        }

        $this->assertTrue($connection->isClosed());
        $this->expectExceptionMessage($failure);
        $connection->getContent();
    }

    /**
     * @param AbstractServer<HttpConnection> $server
     */
    private function start(AbstractServer $server): Connection
    {
        return $server->start(new Request('GET', '/'), new Script('/srv/index.php', '/index.php'), '/srv', []);
    }

    /**
     * @return AbstractServer<HttpConnection>
     */
    private function createServer(bool $isTransferFailing = false): AbstractServer
    {
        return new
        /**
         * @extends AbstractServer<HttpConnection>
         */
        class($isTransferFailing) extends AbstractServer {
            public function __construct(
                private readonly bool $isTransferFailing,
            ) {
            }

            public function checkAvailability(): void
            {
            }

            public function supportsSession(): bool
            {
                return false;
            }

            public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
            {
                return $this->add(new HttpConnection($request, 'secret', $options), $maxHostConnections);
            }

            protected function open(Connection $connection): void
            {
            }

            protected function transfer(Connection $connection): bool
            {
                return $this->isTransferFailing ? throw new LogicException('transfer') : true;
            }

            protected function release(Connection $connection, ?Throwable $exception): void
            {
                throw new LogicException('release');
            }
        };
    }
}
