<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\Symfony;

use n5s\HttpCli\Bridge\Symfony\CliClient;
use n5s\HttpCli\Client;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reading responses while others are running, and giving them up.
 */
final class CliClientStreamTest extends AbstractHttpCliTestCase
{
    /**
     * Makes a script wait for the file named by its "wait" parameter, and create the one named by "create". The tests
     * decide so of the order of the scripts, whatever the speed of the machine.
     */
    private const string SYNCHRONIZE = <<<'PHP'
        <?php
        function wait_for(string $pattern, int $count = 1): void
        {
            for ($end = microtime(true) + 15; count(glob(dirname(__DIR__) . '/' . $pattern)) < $count; usleep(2000)) {
                if (microtime(true) > $end) {
                    exit('nothing came');
                }

                clearstatcache();
            }
        }

        if (isset($_GET['create'])) {
            touch(dirname(__DIR__) . '/' . $_GET['create']);
        }

        if (isset($_GET['wait'])) {
            wait_for($_GET['wait'], (int) ($_GET['count'] ?? 1));
        }

        if (isset($_GET['to'])) {
            header('Location: ' . $_GET['to']);
            exit;
        }

        echo 'done';
        PHP;

    public function testStreamSingleResponse(): void
    {
        $this->createTestFile('stream', '<?php echo "Stream content";');
        $client = $this->createClient('stream.php');

        $response = $client->request('GET', 'http://localhost/stream.php');
        $stream = $client->stream($response);

        $chunks = [];
        foreach ($stream as $r => $chunk) {
            $this->assertSame($response, $r);
            $chunks[] = $chunk->getContent();
        }

        $this->assertSame(['', 'Stream content', ''], $chunks);
    }

    public function testStreamMultipleResponses(): void
    {
        $this->createTestFile('stream1', '<?php echo "Stream 1";');
        $this->createTestFile('stream2', '<?php echo "Stream 2";');

        $client1 = $this->createClient('stream1.php');
        $client2 = $this->createClient('stream2.php');

        $response1 = $client1->request('GET', 'http://localhost/stream1.php');
        $response2 = $client2->request('GET', 'http://localhost/stream2.php');

        $stream = $client1->stream([$response1, $response2]);

        $contents = [];
        foreach ($stream as $response => $chunk) {
            $contents[$response === $response1 ? 1 : 2][] = $chunk->getContent();
        }

        ksort($contents);
        $this->assertSame([
            1 => ['', 'Stream 1', ''],
            2 => ['', 'Stream 2', ''],
        ], $contents);
    }

    /**
     * @param callable(ResponseInterface, ResponseInterface): iterable<ResponseInterface> $collect
     */
    #[DataProvider('streamKeysProvider')]
    public function testStreamYieldsEveryResponseWhateverTheKeys(callable $collect): void
    {
        $this->createTestFile('index', '<?php echo $_GET["n"];');
        $client = $this->createClient();

        $first = $client->request('GET', 'http://localhost/index.php?n=1');
        $second = $client->request('GET', 'http://localhost/index.php?n=2');

        $contents = [];
        foreach ($client->stream($collect($first, $second)) as $response => $chunk) {
            if (! $chunk->isFirst() && ! $chunk->isLast()) {
                $contents[] = [$response === $first ? 'first' : 'second', $chunk->getContent()];
            }
        }

        sort($contents);
        $this->assertSame([['first', '1'], ['second', '2']], $contents);
    }

    /**
     * @return iterable<string, array{callable(ResponseInterface, ResponseInterface): iterable<ResponseInterface>}>
     */
    public static function streamKeysProvider(): iterable
    {
        yield 'string keys' => [
            static fn (ResponseInterface $a, ResponseInterface $b): array => [
                'a' => $a,
                'b' => $b,
            ],
        ];
        yield 'list with holes' => [
            static fn (ResponseInterface $a, ResponseInterface $b): array => [
                3 => $a,
                7 => $b,
            ],
        ];
        yield 'iterator with string keys' => [
            static fn (ResponseInterface $a, ResponseInterface $b): \Iterator => new \ArrayIterator([
                'a' => $a,
                'b' => $b,
            ]),
        ];
        // "yield from" keeps the keys of each array, so both responses come with the key 0
        yield 'generator that repeats a key' => [
            static fn (ResponseInterface $a, ResponseInterface $b): \Generator => (static function () use ($a, $b): \Generator {
                yield from [$a];
                yield from [$b];
            })(),
        ];
    }

    public function testStreamYieldsAFirstChunkTheContentThenALastChunk(): void
    {
        $client = $this->createClient();
        $this->createTestFile('index', '<?php echo "body";');

        $chunks = [];
        foreach ($client->stream($client->request('GET', 'http://localhost/')) as $chunk) {
            $chunks[] = [$chunk->isFirst(), $chunk->isLast(), $chunk->getOffset(), $chunk->getContent()];

            $this->assertFalse($chunk->isTimeout());
            $this->assertNull($chunk->getError());
            $this->assertNull($chunk->getInformationalStatus());
        }

        $this->assertSame([
            [true, false, 0, ''],
            [false, false, 0, 'body'],
            [false, true, 4, ''],
        ], $chunks);
    }

    public function testStreamOfAnEmptyBodyHasNoContentChunk(): void
    {
        $this->createTestFile('index', '<?php');
        $client = $this->createClient();

        $this->assertSame(['first', 'last'], self::describeStream($client, $client->request('GET', 'http://localhost/')));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cancelProvider')]
    public function testNoChunkFollowsACancel(callable $shouldCancel, array $expected): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $canceled = $client->request('GET', 'http://localhost/');
        $other = $client->request('GET', 'http://localhost/');

        $this->assertSame($expected, self::describeStream(
            $client,
            $canceled,
            static function (ResponseInterface $response, ChunkInterface $chunk) use ($shouldCancel): void {
                if ($shouldCancel($chunk)) {
                    $response->cancel();
                }
            }
        ));
        // The other response is not affected
        $this->assertSame(['first', 'content: body', 'last'], self::describeStream($client, $other));
    }

    /**
     * @return iterable<string, array{callable(ChunkInterface): bool, list<string>}>
     */
    public static function cancelProvider(): iterable
    {
        yield 'on the first chunk' => [
            static fn (ChunkInterface $chunk): bool => $chunk->isFirst(),
            ['first'],
        ];
        yield 'on the content' => [
            static fn (ChunkInterface $chunk): bool => $chunk->getContent() !== '',
            ['first', 'content: body'],
        ];
    }

    public function testACanceledResponseCanNotBeStreamed(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');
        $response->cancel();

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('Response has been canceled.');

        self::describeStream($client, $response);
    }

    /**
     * @param list<string> $left
     */
    #[DataProvider('abandonedStreamProvider')]
    public function testStreamResumesWhereThePreviousOneStopped(callable $shouldStop, array $left): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');

        foreach ($client->stream($response) as $chunk) {
            if ($shouldStop($chunk)) {
                break;
            }
        }

        $this->assertSame($left, self::describeStream($client, $response));
        $this->assertSame(['last'], self::describeStream($client, $response));
        $this->assertSame('body', $response->getContent());
    }

    /**
     * @return iterable<string, array{callable(ChunkInterface): bool, list<string>}>
     */
    public static function abandonedStreamProvider(): iterable
    {
        yield 'on the first chunk' => [
            static fn (ChunkInterface $chunk): bool => $chunk->isFirst(),
            ['content: body', 'last'],
        ];
        yield 'on the content' => [
            static fn (ChunkInterface $chunk): bool => $chunk->getContent() !== '',
            ['last'],
        ];
    }

    /**
     * @param callable(ResponseInterface): mixed $read
     */
    #[DataProvider('readTheBodyProvider')]
    public function testStreamDoesNotRepeatABodyAlreadyRead(callable $read): void
    {
        $this->createTestFile('index', '<?php echo "[1]";');
        $client = $this->createClient();

        $response = $client->request('GET', 'http://localhost/');
        $read($response);
        $this->assertSame(['last'], self::describeStream($client, $response));

        $response = $client->request('GET', 'http://localhost/');
        $this->assertSame(['first', 'last'], self::describeStream(
            $client,
            $response,
            static function (ResponseInterface $response, ChunkInterface $chunk) use ($read): void {
                if ($chunk->isFirst()) {
                    $read($response);
                }
            }
        ));
    }

    /**
     * @return iterable<string, array{callable(ResponseInterface): mixed}>
     */
    public static function readTheBodyProvider(): iterable
    {
        yield 'getContent()' => [
            static fn (ResponseInterface $response): string => $response->getContent(),
        ];
        yield 'toArray()' => [
            static fn (ResponseInterface $response): array => $response->toArray(),
        ];
    }

    public function testStreamYieldsAResponseGivenTwiceOnlyOnce(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');

        $this->assertSame(['first', 'content: body', 'last'], self::describeStream($client, [$response, $response]));
    }

    public function testStreamRefusesWhatIsNotAResponseOfTheClient(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('null');

        self::describeStream($this->createClient(), [null]);
    }

    public function testResponsesCanBeReadThroughASymfonyDecorator(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = new RetryableHttpClient($this->createClient());

        // The decorator reads the status from a first stream, then the content from a second one
        $response = $client->request('GET', 'http://localhost/');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('body', $response->getContent());

        $this->assertSame(
            ['first', 'content: body', 'last'],
            self::describeStream($client, $client->request('GET', 'http://localhost/'))
        );
    }

    /**
     * @param callable(HttpClientInterface): HttpClientInterface $decorate
     */
    #[DataProvider('streamableClientProvider')]
    public function testToStreamGivesTheWholeBodyEachTime(callable $decorate): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $client = $decorate($this->createClient());
        $response = $client->request('GET', 'http://localhost/');

        $this->assertTrue(method_exists($response, 'toStream'));
        $this->assertSame('body', stream_get_contents($response->toStream()));
        $this->assertSame('body', stream_get_contents($response->toStream()));

        $response = $client->request('GET', 'http://localhost/');

        $this->assertSame(['first', 'content: body', 'last'], self::describeStream($client, $response));
        $this->assertTrue(method_exists($response, 'toStream'));
        $this->assertSame('body', stream_get_contents($response->toStream()));
    }

    /**
     * @return iterable<string, array{callable(HttpClientInterface): HttpClientInterface}>
     */
    public static function streamableClientProvider(): iterable
    {
        yield 'the client itself' => [
            static fn (HttpClientInterface $client): HttpClientInterface => $client,
        ];
        yield 'TraceableHttpClient' => [
            static fn (HttpClientInterface $client): HttpClientInterface => new TraceableHttpClient($client),
        ];
        yield 'RetryableHttpClient' => [
            static fn (HttpClientInterface $client): HttpClientInterface => new RetryableHttpClient($client),
        ];
    }

    public function testARequestDoesNotWaitForTheScript(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $response = $this->createClient()
            ->request('GET', 'http://localhost/?wait=ready');

        $this->assertSame(0, $response->getInfo('http_code'));

        touch($this->tempDir . '/ready');

        $this->assertSame('done', $response->getContent());
    }

    public function testTheScriptsRunAtTheSameTime(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        $responses = [];

        for ($i = 0; $i < 4; ++$i) {
            // Each script waits for the three others
            $responses[] = $client->request('GET', "http://localhost/?create=script-{$i}&wait=script-*&count=4");
        }

        foreach ($responses as $response) {
            $this->assertSame('done', $response->getContent());
        }
    }

    public function testTheFirstResponseThatIsCompleteComesFirst(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        $slow = $client->request('GET', 'http://localhost/?wait=ready');
        $fast = $client->request('GET', 'http://localhost/');
        $chunks = [];

        foreach ($client->stream([$slow, $fast]) as $response => $chunk) {
            if ($chunk->isLast()) {
                touch($this->tempDir . '/ready');
            }

            $chunks[] = $response === $slow ? 'slow: ' . $chunk->getContent() : 'fast: ' . $chunk->getContent();
        }

        $this->assertSame(['fast: ', 'fast: done', 'fast: ', 'slow: ', 'slow: done', 'slow: '], $chunks);
    }

    public function testARedirectIsFollowedWhileAnotherResponseIsReadAndDoesNotWaitForIt(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        $redirected = $client->request('GET', 'http://localhost/?to=' . rawurlencode('/?create=target'));
        // It ends once the script behind the redirect has run, that nobody reads yet
        $other = $client->request('GET', 'http://localhost/?wait=target');

        $this->assertSame('done', $other->getContent());
        $this->assertSame('done', $redirected->getContent());
    }

    public function testARedirectIsFollowedWhileAResponseOfAnotherClientIsRead(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $redirected = $this->createClient()
            ->request('GET', 'http://localhost/?to=' . rawurlencode('/?create=target'));

        $this->assertSame('done', $this->createClient()->request('GET', 'http://localhost/?wait=target')->getContent());
        $this->assertSame('done', $redirected->getContent());
    }

    #[TestWith([['slow', 'fast']])]
    #[TestWith([['fast', 'slow']])]
    public function testTheResponsesOfTwoClientsAreReadTogether(array $names): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $order = [];
        $responses = [];

        foreach ($names as $name) {
            $responses[$name] = $this->createClient()
                ->request('GET', 'http://localhost/' . ($name === 'slow' ? '?wait=ready' : ''));
        }

        foreach ($this->createClient()->stream($responses) as $response => $chunk) {
            if ($chunk->isLast()) {
                $order[] = array_search($response, $responses, true);
                touch($this->tempDir . '/ready');
            }
        }

        $this->assertSame(['fast', 'slow'], $order);
    }

    public function testTheOtherResponsesDoNotWaitForARedirect(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        $redirected = $client->request('GET', 'http://localhost/?to=' . rawurlencode('/?wait=ready'));
        $other = $client->request('GET', 'http://localhost/');
        $order = [];

        foreach ($client->stream([$redirected, $other]) as $response => $chunk) {
            if ($chunk->isLast()) {
                $order[] = $response === $other ? 'other' : 'redirected';
                touch($this->tempDir . '/ready');
            }
        }

        $this->assertSame(['other', 'redirected'], $order);
    }

    public function testARedirectIsFollowedOnceTheFirstScriptIsOver(): void
    {
        $this->createTestFile('index', '<?php
            if ($_SERVER["REQUEST_URI"] === "/target") {
                exit(is_file(__DIR__ . "/over") ? "after" : "before");
            }

            header("Location: /target");
            echo "redirected";
            while (ob_get_level() > 0) { ob_end_flush(); }
            flush();
            usleep(500000);
            touch(__DIR__ . "/over");
        ');

        $this->assertSame('after', $this->createClient()->request('GET', 'http://localhost/')->getContent());
    }

    public function testAShortWaitGivesATimeoutAndTheResponseCanStillBeRead(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        $responses = [
            $client->request('GET', 'http://localhost/?wait=ready'),
            $client->request('GET', 'http://localhost/?wait=ready'),
        ];

        foreach ([0.05, 0.0] as $timeout) {
            $timeouts = [];

            foreach ($client->stream($responses, $timeout) as $response => $chunk) {
                $this->assertTrue($chunk->isTimeout());
                $timeouts[] = $response;
            }

            $this->assertSame($responses, $timeouts);
            $this->assertNull($responses[0]->getInfo('error'));
        }

        touch($this->tempDir . '/ready');

        $this->assertSame(['first', 'content: done', 'last'], self::describeStream($client, $responses[0]));
        $this->assertSame('done', $responses[1]->getContent());
    }

    /**
     * A caller that has something else to do calls it often: it must not wait, and the client must sleep between two looks.
     */
    public function testWaitingTakesNoMoreThanWhatIsAsked(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/?wait=ready');
        $startTime = microtime(true);

        for ($i = 0; $i < 100; ++$i) {
            foreach ($client->stream($response, 0.0) as $chunk) {
                $this->assertTrue($chunk->isTimeout());
            }
        }

        $this->assertLessThan(0.5, microtime(true) - $startTime);

        $cpuTime = self::getCpuTime();

        foreach ($client->stream($response, 1.0) as $chunk) {
            $this->assertTrue($chunk->isTimeout());
        }

        $this->assertLessThan(0.5, self::getCpuTime() - $cpuTime);

        $response->cancel();
    }

    /**
     * The longest one, and it starts again after a chunk: the caller can take its time to read it.
     */
    public function testTheTimeoutOfAStreamIsTheLongestOne(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        // The one with the short timeout ends before the last one: alone, it would reach it
        $responses = [
            $client->request('GET', 'http://localhost/?wait=over-2', [
                'timeout' => 10,
            ]),
            $client->request('GET', 'http://localhost/', [
                'timeout' => 10,
            ]),
            $client->request('GET', 'http://localhost/?wait=over-1', [
                'timeout' => 0.01,
            ]),
        ];
        $last = 0;

        foreach ($client->stream($responses) as $chunk) {
            $this->assertFalse($chunk->isTimeout());

            if ($chunk->isLast()) {
                touch($this->tempDir . '/over-' . ++$last);
            }
        }

        $this->assertSame(3, $last);
    }

    public function testATimeoutThatNobodyChecksIsThrown(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/?wait=ready');

        $this->expectException(TimeoutExceptionInterface::class);
        $this->expectExceptionMessage('Idle timeout reached for "http://localhost/?wait=ready".');

        foreach ($client->stream($response, 0.05) as $chunk) {
            unset($chunk);
        }
    }

    public function testAStatusThatDoesNotComeIsATimeout(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(20);');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/', [
            'timeout' => 0.5,
        ]);
        $this->waitForTheScript($client, $response);

        try {
            $response->getStatusCode();
            $this->fail('Expected a TimeoutExceptionInterface');
        } catch (TimeoutExceptionInterface $e) {
            $this->assertSame('Idle timeout reached for "http://localhost/".', $e->getMessage());
        }

        $this->assertSame('Idle timeout reached for "http://localhost/".', $response->getInfo('error'));
        $this->assertNothingIsLeft();

        $this->expectException(TransportExceptionInterface::class);

        $response->getContent();
    }

    public function testTheRequestsAboveTheLimitOfTheClientWaitForTheirTurn(): void
    {
        $this->createTestFile('index', self::LOG_TURN);
        $client = $this->createLimitedClient(2);
        $responses = array_map(static fn (int $n): ResponseInterface => $client->request('GET', 'http://localhost/?n=' . $n), range(0, 11));

        foreach (array_reverse($responses, true) as $n => $response) {
            $this->assertSame((string) $n, $response->getContent());
        }

        $this->assertRanInTurn(2, 12);
    }

    /**
     * Each limit is longer than a request, and shorter than all of them.
     */
    #[TestWith(['timeout'])]
    #[TestWith(['max_duration'])]
    public function testTheLimitsOfTimeDoNotCountTheWait(string $option): void
    {
        $this->createTestFile('index', '<?php usleep(500000); if (isset($_GET["to"])) { header("Location: " . $_GET["to"]); } echo "done";');
        $client = $this->createLimitedClient(1)->withOptions([
            $option => 4,
        ]);
        // The second request of the first one waits for the others, and both requests of the last one wait
        $responses = array_map(
            static fn (string $query): ResponseInterface => $client->request('GET', 'http://localhost/' . $query),
            ['?to=/', '', '', '', '', '', '', '?to=/']
        );

        foreach (array_reverse($responses) as $response) {
            $this->assertSame('done', $response->getContent());
        }

        $this->assertSame(1, $responses[0]->getInfo('redirect_count'));
        $this->assertSame(1, $responses[7]->getInfo('redirect_count'));
    }

    public function testAResponseWaitsForOnesThatCanTakeLonger(): void
    {
        $this->createTestFile('index', '<?php usleep($_GET["ms"] * 1000); echo "done";');
        $client = $this->createLimitedClient(1);
        $slow = $client->request('GET', 'http://localhost/?ms=5000', [
            'timeout' => 30,
        ]);
        $response = $client->request('GET', 'http://localhost/?ms=0', [
            'timeout' => 3,
        ]);

        $this->assertSame('done', $response->getContent());
        $this->assertSame('done', $slow->getContent());
    }

    /**
     * It would never end: nothing stops the script that keeps the only place.
     */
    public function testAResponseDoesNotWaitForOneThatHasReachedItsTimeout(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createLimitedClient(1);
        $options = [
            'timeout' => 0.5,
        ];
        $blocked = $client->request('GET', 'http://localhost/?wait=ready', $options);
        $waiting = $client->request('GET', 'http://localhost/', $options);

        foreach ([[$waiting], [$blocked, $waiting]] as $responses) {
            $timeouts = [];

            foreach ($client->stream($responses) as $response => $chunk) {
                $this->assertTrue($chunk->isTimeout());
                $timeouts[] = $response;
            }

            $this->assertSame($responses, $timeouts);
        }

        $blocked->cancel();
        // More than what PHP needs to start on a slow machine
        $chunks = [];
        foreach ($client->stream($waiting, 15) as $chunk) {
            $chunks[] = $chunk->getContent();
        }

        $this->assertSame(['', 'done', ''], $chunks);
    }

    /**
     * The caller says how long it can wait, whatever the client does.
     */
    public function testAShortWaitForAResponseThatHasNotItsTurn(): void
    {
        $this->createTestFile('index', self::SYNCHRONIZE);
        $client = $this->createLimitedClient(1);
        $blocked = $client->request('GET', 'http://localhost/?wait=ready');
        $waiting = $client->request('GET', 'http://localhost/');

        foreach ([0.05, 0.0] as $timeout) {
            foreach ($client->stream($waiting, $timeout) as $chunk) {
                $this->assertTrue($chunk->isTimeout());
            }
        }

        touch($this->tempDir . '/ready');
        $this->assertSame('done', $waiting->getContent());
        $this->assertSame('done', $blocked->getContent());
    }

    public function testTheTimeoutIsNotTheOneOfTheWholeResponse(): void
    {
        $this->createTestFile('index', '<?php
            while (ob_get_level() > 0) { ob_end_flush(); }
            for ($i = 0; $i < 4; $i++) { echo $i; flush(); usleep(800000); }
        ');

        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'timeout' => 2.5,
        ]);

        $this->assertSame('0123', $response->getContent());
    }

    public function testAResponseThatComesPostponesTheTimeoutOfTheOthers(): void
    {
        $this->createTestFile('index', '<?php usleep($_GET["ms"] * 1000); echo "done";');
        $client = $this->createClient()->withOptions([
            'timeout' => 4,
        ]);
        $responses = [];

        foreach ([5000, 2000] as $milliseconds) {
            $responses[] = $client->request('GET', 'http://localhost/?ms=' . $milliseconds);
        }

        $this->assertSame(
            ['first', 'content: done', 'last', 'first', 'content: done', 'last'],
            self::describeStream($client, $responses)
        );
    }

    public function testMaxDurationIsTheOneOfAllTheRedirects(): void
    {
        // Each script is fast enough, not the twenty of them
        $this->createTestFile('index', '<?php usleep(300000); header("Location: /?n=" . (($_GET["n"] ?? 0) + 1));');
        $response = $this->createClient()->request('GET', 'http://localhost/', [
            'max_duration' => 2,
        ]);

        try {
            $response->getStatusCode();
            $this->fail('Expected a TransportExceptionInterface');
        } catch (TransportExceptionInterface $e) {
            $this->assertStringStartsWith('Max duration was reached for "http://localhost/', $e->getMessage());
            // As with the clients of Symfony
            $this->assertNotInstanceOf(TimeoutExceptionInterface::class, $e);
        }

        $this->assertStringStartsWith('Max duration was reached for "http://localhost/', $response->getInfo('error'));
    }

    public function testAnErrorThatNobodyCheckedIsThrownWhileStreaming(): void
    {
        $this->createTestFile('index', '<?php http_response_code(404); echo "not found";');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');
        $chunks = [];

        try {
            foreach ($client->stream($response) as $chunk) {
                $chunks[] = $chunk->isFirst();
            }

            $this->fail('Expected a ClientException');
        } catch (ClientException $e) {
            $this->assertSame($response, $e->getResponse());
        }

        $this->assertSame([true], $chunks);
    }

    public function testAResponseThatNobodyReadIsWaitedFor(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' usleep(100000); touch(__DIR__ . "/over");');

        $this->createClient()
            ->request('GET', 'http://localhost/');

        $this->assertFileExists($this->testDocumentRoot . '/over');
        $this->assertNothingIsLeft();
    }

    /**
     * PHP destroys what is left after the shutdown functions, and the objects of a cycle or a static property the last.
     */
    #[TestWith(['$GLOBALS["response"] = $send();'])]
    #[TestWith(['$GLOBALS["response"] = $send(); exit;'])]
    #[TestWith(['final class Holder { public static $response; } Holder::$response = $send();'])]
    #[TestWith(['$holder = new ArrayObject(); $holder["self"] = $holder; $holder["response"] = $send(); unset($holder);'])]
    #[TestWith(['$client->request("GET", "http://localhost/")->getContent(); $GLOBALS["response"] = $send();'])]
    #[TestWith(['$GLOBALS["response"] = $send("http://localhost/?to=" . rawurlencode("/?last=1"));'])]
    public function testAResponseIsWaitedForWhenTheCallerEnds(string $code): void
    {
        $this->createTestFile('index', '<?php
            if (isset($_GET["to"])) { header("Location: " . $_GET["to"]); exit; }
            if ($_SERVER["REQUEST_METHOD"] === "POST" || isset($_GET["last"])) { usleep(300000); touch(__DIR__ . "/over"); }
        ');

        $process = $this->runCaller($code);

        $this->assertSame('', $process->getErrorOutput() . $process->getOutput());
        $this->assertSame(0, $process->getExitCode());
        $this->assertFileExists($this->testDocumentRoot . '/over');
    }

    /**
     * Their timeout is longer than a script, and shorter than all of them.
     */
    public function testTheResponsesThatWaitForTheirTurnAreWaitedForWhenTheCallerEnds(): void
    {
        $this->createTestFile('index', '<?php usleep(1500000); touch(__DIR__ . "/over" . $_GET["n"]);');

        $process = $this->runCaller(<<<'PHP'
            $client = new n5s\HttpCli\Bridge\Symfony\CliClient(new n5s\HttpCli\Client($argv[1], maxHostConnections: 1), ['timeout' => 3.5]);
            foreach ([1, 2, 3] as $n) {
                $GLOBALS['response' . $n] = $client->request('GET', 'http://localhost/?n=' . $n);
            }
            PHP);

        $this->assertSame('', $process->getErrorOutput() . $process->getOutput());
        $this->assertCount(3, glob($this->testDocumentRoot . '/over*') ?: []);
    }

    public function testAResponseIsNotWaitedForAfterAFatalError(): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(20);');

        $this->runCaller(<<<'PHP'
            ini_set('display_errors', '0');
            $GLOBALS['response'] = $send();
            while (! is_file(dirname($argv[1]) . '/directory')) {
                foreach ($client->stream($GLOBALS['response'], 0.05) as $chunk) {
                    $chunk->isTimeout();
                }
                clearstatcache();
            }
            throw new Exception('fatal');
            PHP);

        $this->assertNothingIsLeft();
    }

    public function testAnErrorThatNobodyReadIsThrown(): void
    {
        $this->createTestFile('index', '<?php http_response_code(404);');

        $this->expectException(ClientException::class);

        $this->createClient()
            ->request('GET', 'http://localhost/');
    }

    #[DataProvider('provideWaysToGiveUp')]
    public function testAResponseThatIsGivenUpStopsPhp(callable $giveUp): void
    {
        $this->createTestFile('index', '<?php ' . self::REMEMBER . ' sleep(20); touch(__DIR__ . "/over");');
        $client = $this->createClient();
        $response = $client->request('GET', 'http://localhost/');
        $this->waitForTheScript($client, $response);

        $giveUp($response, $client);

        try {
            $this->assertNothingIsLeft();
        } finally {
            unset($GLOBALS['stream']);
        }

        $this->assertFileDoesNotExist($this->testDocumentRoot . '/over');
    }

    /**
     * @return iterable<string, array{callable}>
     */
    public static function provideWaysToGiveUp(): iterable
    {
        yield 'cancel()' => [static function (ResponseInterface $response): void {
            $response->cancel();
        }];
        yield 'cancel() while a stream that has stopped is kept' => [static function (ResponseInterface $response, HttpClientInterface $client): void {
            $stream = $client->stream($response, 0.01);

            foreach ($stream as $chunk) {
                if ($chunk->isTimeout()) {
                    break;
                }
            }

            $response->cancel();
            // Until the end of the test
            $GLOBALS['stream'] = $stream;
        }];
        // The clients of Symfony don't wait again for a response that has already been too long
        yield 'destroyed after a timeout' => [static function (ResponseInterface &$response): void {
            $response = null;
        }];
    }

    public function testACanceledResponseThrows(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $response = $this->createClient()
            ->request('GET', 'http://localhost/');
        $response->cancel();

        $this->assertTrue($response->getInfo('canceled'));

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('Response has been canceled.');

        $response->getContent();
    }

    /**
     * Run code that uses a client in a process of its own.
     */
    private function runCaller(string $code): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'display_errors=1', '-r', sprintf(
            'require %s; $client = new n5s\HttpCli\Bridge\Symfony\CliClient(new n5s\HttpCli\Client($argv[1])); $send = static fn (string $url = "http://localhost/"): object => $client->request("POST", $url); %s',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            $code
        ), $this->testDocumentRoot], $this->tempDir);
        $process->run();

        return $process;
    }

    /**
     * PHP only runs once the client moves the request.
     */
    private function waitForTheScript(HttpClientInterface $client, ResponseInterface $response): void
    {
        for ($end = microtime(true) + 15; ! is_file($this->tempDir . '/directory') && microtime(true) < $end; clearstatcache()) {
            foreach ($client->stream($response, 0.05) as $chunk) {
                $this->assertTrue($chunk->isTimeout());
            }
        }

        $this->assertFileExists($this->tempDir . '/directory');
    }

    /**
     * @param ResponseInterface|iterable<ResponseInterface> $responses
     * @param (callable(ResponseInterface, ChunkInterface): void)|null $onChunk
     * @return list<string>
     */
    private static function describeStream(HttpClientInterface $client, ResponseInterface|iterable $responses, ?callable $onChunk = null): array
    {
        $chunks = [];

        // The usual way to read a stream: each chunk matches one branch only
        foreach ($client->stream($responses) as $response => $chunk) {
            if ($chunk->isFirst()) {
                $chunks[] = 'first';
            } elseif ($chunk->isLast()) {
                $chunks[] = 'last';
            } else {
                $chunks[] = 'content: ' . $chunk->getContent();
            }

            if ($onChunk !== null) {
                $onChunk($response, $chunk);
            }
        }

        return $chunks;
    }

    private function createLimitedClient(int $maxHostConnections): CliClient
    {
        return new CliClient(new Client($this->testDocumentRoot, maxHostConnections: $maxHostConnections));
    }

    private function createClient(string $file = 'index.php'): CliClient
    {
        return new CliClient(new Client($this->testDocumentRoot, $file));
    }
}
