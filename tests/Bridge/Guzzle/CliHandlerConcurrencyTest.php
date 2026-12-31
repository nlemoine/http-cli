<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\Guzzle;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\CancellationException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use n5s\HttpCli\Bridge\Guzzle\CliHandler;
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Several requests at the same time. The scripts wait for each other with files rather than for a time: a slow machine
 * changes nothing.
 */
final class CliHandlerConcurrencyTest extends AbstractHttpCliTestCase
{
    private Client $httpCliClient;

    private HandlerStack $handler;

    private GuzzleClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        // Creates the file "create", then waits for the files "wait"
        $this->createTestFile('index', <<<'PHP'
            <?php
            $directory = dirname(__DIR__) . '/';
            $end = microtime(true) + 20;
            if (isset($_GET['create'])) {
                touch($directory . $_GET['create']);
            }
            foreach ($_GET['wait'] ?? [] as $file) {
                while (! file_exists($directory . $file)) {
                    if (microtime(true) > $end) {
                        exit($file . ' is missing');
                    }
                    usleep(5000);
                    clearstatcache();
                }
            }
            if (isset($_GET['location'])) {
                header('Location: ' . $_GET['location'], true, 302);
            }
            echo $_GET['echo'] ?? 'OK';
            PHP);
        $this->httpCliClient = new Client($this->testDocumentRoot, staticFiles: new StaticFiles());
        $this->handler = HandlerStack::create(new CliHandler($this->httpCliClient));
        $this->client = new GuzzleClient([
            'handler' => $this->handler,
            'base_uri' => 'http://localhost/',
        ]);
    }

    public function testRequestsOverlap(): void
    {
        $names = ['a', 'b', 'c', 'd'];
        $promises = [];

        foreach ($names as $name) {
            $promises[$name] = $this->client->getAsync('/', [
                RequestOptions::QUERY => [
                    'create' => $name,
                    'wait' => $names,
                    'echo' => $name,
                ],
            ]);
            $this->assertSame(PromiseInterface::PENDING, $promises[$name]->getState());
        }

        $this->assertSame(array_combine($names, $names), array_map(self::getBody(...), Utils::unwrap($promises)));
    }

    public function testPool(): void
    {
        $requests = static function (): iterable {
            // Each request needs the one of the same pair
            foreach ([
                'a' => 'b',
                'b' => 'a',
                'c' => 'd',
                'd' => 'c',
            ] as $create => $wait) {
                yield new Request('GET', "http://localhost/?create={$create}&wait[]={$wait}&echo={$create}");
            }
        };

        $responses = Pool::batch($this->client, $requests(), [
            'concurrency' => 2,
        ]);

        $this->assertSame(['a', 'b', 'c', 'd'], array_map(self::getBody(...), $responses));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheRequestsAboveTheLimitOfTheClientWaitForTheirTurn(bool $isPool): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $client = $this->createLimitedClient(2);
        $requests = array_map(static fn (int $n): Request => new Request('GET', 'http://localhost/?n=' . $n), range(0, 11));

        $responses = $isPool
            ? Pool::batch($client, $requests, [
                'concurrency' => 12,
            ])
            : Utils::unwrap(array_map(static fn (Request $request): PromiseInterface => $client->sendAsync($request), $requests));

        $this->assertSame(array_map(strval(...), range(0, 11)), array_map(self::getBody(...), $responses));
        $this->assertRanInTurn(2, 12);
    }

    /**
     * Its request must not keep the only place for itself.
     */
    #[TestWith([RequestOptions::ON_HEADERS])]
    #[TestWith([RequestOptions::SINK])]
    #[TestWith([RequestOptions::ON_STATS])]
    #[TestWith(['then'])]
    public function testACallbackCanSendAnotherRequestWhateverTheLimit(string $option): void
    {
        $this->failAfter(60);
        $client = $this->createLimitedClient(1);
        $inner = null;
        $callback = static function () use ($client, &$inner): void {
            $inner = self::getBody($client->get('/?echo=inner'));
        };
        $options = $option === 'then' ? [] : [
            $option => self::createCallback($option, $callback),
        ];
        $promise = $client->getAsync('/?echo=outer', $options);
        $waiting = $client->getAsync('/?echo=waiting');

        if ($option === 'then') {
            $promise = $promise->then(static function (ResponseInterface $response) use ($callback): ResponseInterface {
                $callback();

                return $response;
            });
        }

        $this->assertSame('outer', self::getBody($promise->wait()));
        $this->assertSame('inner', $inner);
        $this->assertSame('waiting', self::getBody($waiting->wait()));
    }

    public function testRedirectsRetriesAndDelaysWithOnePlace(): void
    {
        $client = $this->createLimitedClient(1);
        $this->handler->push(Middleware::retry(
            static fn (int $retries, RequestInterface $request): bool => $retries < 2 && $request->getUri()->getPath() === '/retry',
            static fn (): int => 1,
        ));
        $promises = [
            $client->getAsync('/?location=' . rawurlencode('/?echo=target')),
            $client->getAsync('/retry?echo=retried'),
            $client->getAsync('/?echo=delayed', [
                RequestOptions::DELAY => 1,
            ]),
            // It would keep the place, if it were counted before it starts
            $client->getAsync('/', [
                RequestOptions::DELAY => 600_000,
            ]),
            $client->getAsync('/?echo=last'),
        ];
        $delayed = $promises[3];
        unset($promises[3]);

        $this->assertSame(['target', 'retried', 'delayed', 'last'], array_map(self::getBody(...), array_values(Utils::unwrap($promises))));
        $delayed->cancel();
    }

    public function testARedirectIsFollowedWhileAnotherRequestIsWaitedFor(): void
    {
        $redirect = $this->client->getAsync('/', [
            RequestOptions::QUERY => [
                'location' => '/?create=redirected&echo=target',
            ],
        ]);
        $other = $this->client->getAsync('/?wait[]=redirected');

        $this->assertSame('OK', self::getBody($other->wait()));
        $this->assertSame('target', self::getBody($redirect->wait()));
    }

    public function testARetryStartsWhileAnotherRequestIsWaitedFor(): void
    {
        $this->handler->push(Middleware::retry(
            static fn (int $retries, RequestInterface $request): bool => $retries === 0 && $request->getUri()->getPath() === '/retry',
            static fn (): int => 200,
        ));
        $retried = $this->client->getAsync('/retry?wait[]=other&create=retried');
        $other = $this->client->getAsync('/?create=other&wait[]=retried');

        $this->assertSame('OK', self::getBody($other->wait()));
        $this->assertSame('OK', self::getBody($retried->wait()));
    }

    public function testAPromiseIsSettledWhileAnotherOneIsWaitedFor(): void
    {
        $statusCode = null;
        // Larger than what the system keeps for PHP while nobody reads it
        $this->createTestFile('large', '<?php echo str_repeat("a", 5_000_000); touch(dirname(__DIR__) . "/end");');
        $sink = $this->tempDir . '/sink';
        $promise = $this->client->getAsync('/large.php', [
            RequestOptions::SINK => $sink,
        ])->then(static function (ResponseInterface $response) use (&$statusCode): void {
            $statusCode = $response->getStatusCode();
        });

        // PHP needs some time to stop after the end of the script
        $this->client->get('/?wait[]=end');
        $this->client->get('/');

        $this->assertSame(200, $statusCode);
        $this->assertSame(PromiseInterface::FULFILLED, $promise->getState());
        $this->assertSame(md5(str_repeat('a', 5_000_000)), md5_file($sink));
    }

    public function testADelayedRequestLetsTheOthersGo(): void
    {
        $delayed = $this->client->getAsync('/?create=delayed', [
            RequestOptions::DELAY => 600_000,
        ]);

        $this->assertSame('OK', self::getBody($this->client->get('/')));
        $this->assertSame(PromiseInterface::PENDING, $delayed->getState());

        $delayed->cancel();
        $this->assertSame('OK', self::getBody($this->client->get('/')));
        $this->assertFileDoesNotExist($this->tempDir . '/delayed');
    }

    /**
     * PHP keeps the file of a session locked until the script ends.
     */
    public function testRequestsWithTheSameSession(): void
    {
        $this->createTestFile('session', '<?php session_start(); usleep(200_000); echo $_SESSION["count"] = ($_SESSION["count"] ?? 0) + 1;');
        $options = [
            RequestOptions::COOKIES => new CookieJar(),
        ];
        // PHP can refuse an ID that it has not created
        $this->client->get('/session.php', $options);

        $responses = Utils::unwrap([
            $this->client->getAsync('/session.php', $options),
            $this->client->getAsync('/session.php', $options),
        ]);
        $counts = array_map(self::getBody(...), $responses);
        sort($counts);

        $this->assertSame(['2', '3'], $counts);
    }

    public function testCancelStopsPhp(): void
    {
        $this->createTestFile('slow', '<?php ' . self::REMEMBER . ' sleep(60);');
        $promise = $this->client->getAsync('/slow.php');
        $this->client->get('/?wait[]=directory');

        $promise->cancel();

        $this->assertNothingIsLeft();
        $this->expectException(CancellationException::class);
        $promise->wait();
    }

    public function testACanceledRequestIsNeverStarted(): void
    {
        $this->client->getAsync('/?create=canceled')->cancel();

        $this->assertSame('OK', self::getBody($this->client->get('/')));
        $this->assertFileDoesNotExist($this->tempDir . '/canceled');
    }

    /**
     * As with the handlers of Guzzle: nothing moves before the caller waits, so it has its promise by then.
     */
    public function testACallbackIsNeverCalledBeforeTheCallerHasThePromise(): void
    {
        file_put_contents($this->testDocumentRoot . '/file.txt', 'OK');
        $calls = 0;

        $promise = $this->client->getAsync('/file.txt', [
            RequestOptions::ON_HEADERS => static function () use (&$calls): void {
                $calls++;
            },
        ]);

        $this->assertSame(0, $calls);
        $promise->wait();
        $this->assertSame(1, $calls);
    }

    public function testACallbackCanCancelARequestThatIsNotStarted(): void
    {
        file_put_contents($this->testDocumentRoot . '/file.txt', 'OK');
        $other = null;
        $promise = $this->client->getAsync('/file.txt', [
            RequestOptions::ON_HEADERS => static function () use (&$other): void {
                $other?->cancel();
            },
        ]);
        $other = $this->client->getAsync('/?create=canceled');

        $this->assertSame('OK', self::getBody($promise->wait()));
        $this->assertSame(PromiseInterface::REJECTED, $other->getState());
        $this->assertSame('OK', self::getBody($this->client->get('/')));
        $this->assertFileDoesNotExist($this->tempDir . '/canceled');
    }

    /**
     * The client lives longer, and other handlers can use it.
     */
    public function testPhpStopsWithTheHandler(): void
    {
        $this->createTestFile('slow', '<?php ' . self::REMEMBER . ' sleep(60);');
        $promise = $this->client->getAsync('/slow.php');
        $this->client->get('/?wait[]=directory');

        unset($promise, $this->client, $this->handler);
        gc_collect_cycles();

        $this->assertNothingIsLeft();
        $this->assertSame('OK', self::getBody((new CliHandler($this->httpCliClient))(new Request('GET', 'http://localhost/'))->wait()));
    }

    public function testTheCallbacksAreCalledBeforeTheEndOfTheScript(): void
    {
        $this->createTestFile('parts', <<<'PHP'
            <?php
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            foreach (['headers', 'body'] as $file) {
                echo $file;
                flush();
                $end = microtime(true) + 20;
                while (! file_exists(dirname(__DIR__) . '/' . $file)) {
                    if (microtime(true) > $end) {
                        exit(' is missing');
                    }
                    usleep(5000);
                    clearstatcache();
                }
            }
            PHP);
        $sink = $this->tempDir . '/sink';

        $response = $this->client->get('/parts.php', [
            RequestOptions::SINK => $sink,
            RequestOptions::ON_HEADERS => fn (): bool => touch($this->tempDir . '/headers'),
            RequestOptions::PROGRESS => function (int $downloadSize, int $downloaded) use ($sink): void {
                if ($downloaded === strlen('headersbody') && file_get_contents($sink) === 'headersbody') {
                    touch($this->tempDir . '/body');
                }
            },
        ]);

        $this->assertSame('headersbody', self::getBody($response));
    }

    public function testACallbackThatThrowsStopsOnlyItsRequest(): void
    {
        $this->createTestFile('slow', '<?php ' . self::REMEMBER . ' echo "body"; while (ob_get_level() > 0) { ob_end_flush(); } flush(); sleep(60);');
        $error = new RuntimeException('Not this one');
        $promise = $this->client->getAsync('/slow.php', [
            RequestOptions::ON_HEADERS => static fn () => throw $error,
        ]);
        $other = $this->client->getAsync('/?wait[]=directory');

        try {
            $promise->wait();
            $this->fail('The promise should be rejected');
        } catch (RequestException $e) {
            $this->assertSame($error, $e->getPrevious());
        }

        $this->assertNothingIsLeft();
        $this->assertSame('OK', self::getBody($other->wait()));
    }

    /**
     * PHP is not started for the file: its callbacks are called by the handler itself.
     */
    #[TestWith(['/', RequestOptions::ON_HEADERS])]
    #[TestWith(['/', RequestOptions::SINK])]
    #[TestWith(['/file.txt', RequestOptions::ON_HEADERS])]
    #[TestWith(['/file.txt', RequestOptions::SINK])]
    public function testACallbackCanSendAnotherRequest(string $path, string $option): void
    {
        file_put_contents($this->testDocumentRoot . '/file.txt', 'OK');
        $inner = null;

        $response = $this->client->get($path, [
            $option => self::createCallback($option, function () use (&$inner): void {
                $inner = self::getBody($this->client->get('/?echo=inner', [
                    RequestOptions::DELAY => 1,
                ]));
            }),
        ]);

        $this->assertSame('inner', $inner);
        $this->assertSame('OK', self::getBody($response));
    }

    /**
     * It would wait forever: nothing more comes before the callback returns.
     */
    #[TestWith(['/', RequestOptions::ON_HEADERS])]
    #[TestWith(['/', RequestOptions::SINK])]
    #[TestWith(['/file.txt', RequestOptions::ON_HEADERS])]
    #[TestWith(['/file.txt', RequestOptions::SINK])]
    public function testACallbackCanNotWaitForItsOwnRequest(string $path, string $option): void
    {
        file_put_contents($this->testDocumentRoot . '/file.txt', 'OK');
        $promise = null;
        $promise = $this->client->getAsync($path, [
            $option => self::createCallback($option, function () use (&$promise): void {
                touch($this->tempDir . '/called');
                $promise?->wait();
            }),
        ]);

        $this->assertSame('OK', self::getBody($this->client->get('/?wait[]=called')));
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('A callback can not wait for a request whose callback is running, such as its own.');
        $promise->wait();
    }

    #[TestWith(['/', RequestOptions::ON_HEADERS])]
    #[TestWith(['/file.txt', RequestOptions::ON_HEADERS])]
    #[TestWith(['/', RequestOptions::ON_STATS])]
    public function testACallbackCanCancelItsOwnRequest(string $path, string $option): void
    {
        file_put_contents($this->testDocumentRoot . '/file.txt', 'OK');
        $promise = null;
        $promise = $this->client->getAsync($path, [
            $option => static function () use (&$promise): void {
                $promise?->cancel();
            },
        ]);

        $this->expectException(CancellationException::class);
        $promise->wait();
    }

    private function createLimitedClient(int $maxHostConnections): GuzzleClient
    {
        $this->handler->setHandler(new CliHandler(new Client($this->testDocumentRoot, maxHostConnections: $maxHostConnections)));

        return $this->client;
    }

    /**
     * @return Closure|StreamInterface The value of the option that calls the function
     */
    private static function createCallback(string $option, Closure $callback): Closure|StreamInterface
    {
        if ($option !== RequestOptions::SINK) {
            return static fn () => $callback();
        }

        $stream = Psr7\Utils::streamFor('');

        return FnStream::decorate($stream, [
            'write' => static function (string $data) use ($callback, $stream): int {
                $callback();

                return $stream->write($data);
            },
        ]);
    }

    private static function getBody(ResponseInterface $response): string
    {
        return (string) $response->getBody();
    }
}
