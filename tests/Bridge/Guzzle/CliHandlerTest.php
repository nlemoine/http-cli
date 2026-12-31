<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Bridge\Guzzle;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use n5s\HttpCli\Bridge\Guzzle\CliHandler;
use n5s\HttpCli\Client;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Process;

class CliHandlerTest extends AbstractHttpCliTestCase
{
    // Basic Request Tests
    public function testHandlerReturnsPromise(): void
    {
        $this->createTestFile('index', '<?php echo "Hello World";');
        $handler = $this->createHandler('index.php');

        $request = new Request('GET', 'http://localhost/');
        $promise = ($handler)($request);

        $this->assertSame(PromiseInterface::PENDING, $promise->getState());
    }

    public function testBasicGetRequest(): void
    {
        $this->createTestFile('index', '<?php echo "Hello World";');
        $handler = $this->createHandler('index.php');

        $request = new Request('GET', 'http://localhost/');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('Hello World', (string) $response->getBody());
    }

    public function testGetRequestWithQueryParams(): void
    {
        $this->createTestFile('query', '<?php echo json_encode($_GET);');
        $handler = $this->createHandler('query.php');

        $request = new Request('GET', 'http://localhost/query.php?foo=bar&baz=qux');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $body = json_decode((string) $response->getBody(), true);
        $this->assertEquals('bar', $body['foo']);
        $this->assertEquals('qux', $body['baz']);
    }

    public function testHeaderNameMadeOfDigits(): void
    {
        $this->createTestFile('index', '<?php echo json_encode($_SERVER["HTTP_123"] ?? null);');
        $handler = $this->createHandler();

        $response = ($handler)(new Request('GET', 'http://localhost/', [
            '123' => 'x',
        ]))->wait();

        $this->assertSame('x', json_decode((string) $response->getBody(), true));
    }

    public function testResponseHeaderNameMadeOfDigits(): void
    {
        $this->createTestFile('index', '<?php header("123: x");');
        $handler = $this->createHandler();

        $response = ($handler)(new Request('GET', 'http://localhost/'), [
            RequestOptions::DECODE_CONTENT => true,
        ])->wait();

        $this->assertSame(['x'], $response->getHeader('123'));
    }

    public function testPutRequestAddsContentLengthHeader(): void
    {
        $this->createTestFile('headers', '<?php echo json_encode([
            "content_length" => $_SERVER["CONTENT_LENGTH"] ?? null,
        ]);');
        $handler = $this->createHandler('headers.php');

        $request = new Request('PUT', 'http://localhost/headers.php');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $body = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('content_length', $body);
        $this->assertEquals('0', $body['content_length']);
    }

    public function testPostRequestWithEmptyBodyAddsContentLengthHeader(): void
    {
        $this->createTestFile('headers', '<?php echo json_encode([
            "content_length" => $_SERVER["CONTENT_LENGTH"] ?? null,
        ]);');
        $handler = $this->createHandler('headers.php');

        $request = new Request('POST', 'http://localhost/headers.php');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $body = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('content_length', $body);
        $this->assertEquals('0', $body['content_length']);
    }

    // Headers Tests
    public function testRequestWithCustomHeaders(): void
    {
        $this->createTestFile('headers', '<?php echo json_encode([
            "x_custom_header" => $_SERVER["HTTP_X_CUSTOM_HEADER"] ?? null,
            "accept" => $_SERVER["HTTP_ACCEPT"] ?? null,
        ]);');
        $handler = $this->createHandler('headers.php');

        $request = new Request('GET', 'http://localhost/headers.php', [
            'X-Custom-Header' => 'CustomValue',
            'Accept' => 'application/json',
        ]);
        $promise = ($handler)($request);
        $response = $promise->wait();

        $body = json_decode((string) $response->getBody(), true);
        $this->assertEquals('CustomValue', $body['x_custom_header']);
        $this->assertEquals('application/json', $body['accept']);
    }

    // DELAY Option Tests
    #[TestWith([500])]
    #[TestWith([500.5])]
    public function testDelay(int|float $delay): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $startTime = microtime(true);
        $cpuTime = self::getCpuTime();

        $response = $this->createHandler()(new Request('GET', 'http://localhost/'), [
            // Well above the time PHP needs to start
            RequestOptions::DELAY => $delay,
        ])->wait();

        $this->assertSame('OK', (string) $response->getBody());
        $this->assertGreaterThanOrEqual(0.45, microtime(true) - $startTime);
        // It sleeps, rather than to look at the clock again and again
        $this->assertLessThan(0.3, self::getCpuTime() - $cpuTime);
    }

    public function testTransferExceptionFromTheSinkIsKeptAsIs(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        $request = new Request('GET', 'http://localhost/');
        $sinkError = new ConnectException('sink failed', $request);
        $sink = FnStream::decorate(Utils::streamFor(''), [
            'write' => static function () use ($sinkError): never {
                throw $sinkError;
            },
        ]);

        $stats = null;
        $options = [
            RequestOptions::SINK => $sink,
            RequestOptions::ON_STATS => function (TransferStats $transferStats) use (&$stats): void {
                $stats = $transferStats;
            },
        ];

        try {
            ($handler)($request, $options)->wait();
            $this->fail('The promise should be rejected');
        } catch (ConnectException $e) {
            $this->assertSame($sinkError, $e);
            $this->assertInstanceOf(TransferStats::class, $stats);
            $this->assertSame($sinkError, $stats->getHandlerErrorData());
        }
    }

    // ON_STATS Callback Tests
    public function testOnStatsExceptionIsRethrownAfterASingleCall(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        $calls = 0;
        $statsError = new \RuntimeException('on_stats failed');
        $options = [
            RequestOptions::ON_STATS => function () use (&$calls, $statsError): void {
                $calls++;
                throw $statsError;
            },
        ];

        try {
            ($handler)(new Request('GET', 'http://localhost/'), $options)->wait();
            $this->fail('The on_stats exception should propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame($statsError, $e);
        }

        $this->assertSame(1, $calls);
    }

    public function testOnStatsCallbackIsInvoked(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        $statsReceived = null;

        $request = new Request('GET', 'http://localhost/');
        $options = [
            RequestOptions::ON_STATS => function (TransferStats $stats) use (&$statsReceived): void {
                $statsReceived = $stats;
            },
        ];

        $promise = ($handler)($request, $options);
        $promise->wait();

        $this->assertInstanceOf(TransferStats::class, $statsReceived);
        $this->assertSame($request, $statsReceived->getRequest());
        $this->assertInstanceOf(ResponseInterface::class, $statsReceived->getResponse());
        $this->assertNull($statsReceived->getHandlerErrorData());
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideErrorOutputs')]
    public function testOnStatsGetsTheErrorOutput(string $code, array $options, bool $isRejected, string $expected): void
    {
        $this->createTestFile('index', '<?php ' . $code);
        $errorOutput = null;

        $result = $this->createHandler()(new Request('GET', 'http://localhost/'), $options + [
            RequestOptions::ON_STATS => static function (TransferStats $stats) use (&$errorOutput): void {
                $errorOutput = $stats->getHandlerStat('error_output');
            },
        ])->then(null, static fn (\Throwable $reason): \Throwable => $reason)->wait();

        $this->assertSame($isRejected, $result instanceof GuzzleException);
        $this->assertStringContainsString($expected, $errorOutput);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool, string}>
     */
    public static function provideErrorOutputs(): iterable
    {
        yield 'fatal error' => ['unknown_function();', [], false, 'Call to undefined function unknown_function()'];
        yield 'body that ends too early' => ['file_put_contents("php://stderr", "message"); header("Content-Encoding: gzip"); echo substr(gzencode("body"), 0, -4);', [
            RequestOptions::DECODE_CONTENT => true,
        ], true, 'message'];
        yield 'callback that throws' => ['file_put_contents("php://stderr", "message"); echo "body";', [
            RequestOptions::ON_HEADERS => static fn () => throw new \LogicException(),
        ], true, 'message'];
    }

    public function testOnStatsTransferTimeIsPositive(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        $transferTime = null;

        $request = new Request('GET', 'http://localhost/');
        $options = [
            RequestOptions::ON_STATS => function (TransferStats $stats) use (&$transferTime): void {
                $transferTime = $stats->getTransferTime();
            },
        ];

        $promise = ($handler)($request, $options);
        $promise->wait();

        $this->assertNotNull($transferTime);
        $this->assertGreaterThan(0, $transferTime);
    }

    public function testOnStatsNotInvokedWhenNotProvided(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        // This test just ensures no errors occur when on_stats is not provided
        $request = new Request('GET', 'http://localhost/');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
    }

    // ON_HEADERS Callback Tests
    public function testOnHeadersCallbackIsInvoked(): void
    {
        $this->createTestFile('custom_headers', '<?php
            header("X-Custom-Response: TestValue");
            echo "OK";
        ');
        $handler = $this->createHandler('custom_headers.php');

        $headersResponse = null;

        $request = new Request('GET', 'http://localhost/custom_headers.php');
        $options = [
            RequestOptions::ON_HEADERS => function (ResponseInterface $response) use (&$headersResponse): void {
                $headersResponse = $response;
            },
        ];

        $promise = ($handler)($request, $options);
        $promise->wait();

        $this->assertInstanceOf(ResponseInterface::class, $headersResponse);
    }

    public function testOnHeadersExceptionRejectsPromise(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        $request = new Request('GET', 'http://localhost/');
        $options = [
            RequestOptions::ON_HEADERS => function (ResponseInterface $response): void {
                throw new \Exception('Headers callback error');
            },
        ];

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('An error was encountered during the on_headers event');

        $promise = ($handler)($request, $options);
        $promise->wait();
    }

    public function testOnHeadersReceivesTheRequest(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        $receivedRequest = null;
        $request = new Request('POST', 'http://localhost/path?x=1');
        $options = [
            RequestOptions::ON_HEADERS => function (ResponseInterface $response, RequestInterface $request) use (&$receivedRequest): void {
                $receivedRequest = $request;
            },
        ];

        ($handler)($request, $options)->wait();

        $this->assertInstanceOf(RequestInterface::class, $receivedRequest);
        $this->assertSame('POST', $receivedRequest->getMethod());
        $this->assertSame('http://localhost/path?x=1', (string) $receivedRequest->getUri());
    }

    public function testOnHeadersFailureCarriesResponseAndPrevious(): void
    {
        $this->createTestFile('index', '<?php http_response_code(201); echo "OK";');
        $handler = $this->createHandler('index.php');

        $callbackError = new \Exception('Headers callback error');
        $request = new Request('GET', 'http://localhost/');
        $options = [
            RequestOptions::ON_HEADERS => function () use ($callbackError): void {
                throw $callbackError;
            },
        ];

        try {
            ($handler)($request, $options)->wait();
            $this->fail('The promise should be rejected');
        } catch (RequestException $e) {
            $this->assertSame($callbackError, $e->getPrevious());
            $this->assertSame($request, $e->getRequest());

            if (class_exists(ResponseException::class)) {
                // Guzzle 8: the response lives on ResponseException
                $this->assertInstanceOf(ResponseException::class, $e);
                $this->assertSame(201, $e->getResponse()->getStatusCode());
            } else {
                // Guzzle 7: RequestException carries the response
                $this->assertSame(RequestException::class, $e::class);
                $this->assertTrue($e->hasResponse());
                $this->assertSame(201, $e->getResponse()?->getStatusCode());
            }
        }
    }

    public function testOnHeadersErrorRejectsAndReportsStats(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = $this->createHandler('index.php');

        $stats = null;
        $request = new Request('GET', 'http://localhost/');
        $options = [
            RequestOptions::ON_HEADERS => function (): void {
                throw new \Error('Not an Exception');
            },
            RequestOptions::ON_STATS => function (TransferStats $transferStats) use (&$stats): void {
                $stats = $transferStats;
            },
        ];

        try {
            ($handler)($request, $options)->wait();
            $this->fail('The promise should be rejected');
        } catch (RequestException $e) {
            $this->assertInstanceOf(\Error::class, $e->getPrevious());
            $this->assertInstanceOf(TransferStats::class, $stats);
            $this->assertSame($e, $stats->getHandlerErrorData());
            $this->assertNotNull($stats->getResponse());
        }
    }

    public function testInvalidResponseRejectsAndReportsStats(): void
    {
        // PHP sends this header, but PSR-7 refuses its value
        $this->createTestFile('index', '<?php header("X-A: a\x01"); echo "OK";');
        $handler = $this->createHandler('index.php');

        $stats = null;
        $request = new Request('GET', 'http://localhost/');
        $options = [
            RequestOptions::ON_STATS => function (TransferStats $transferStats) use (&$stats): void {
                $stats = $transferStats;
            },
        ];

        try {
            ($handler)($request, $options)->wait();
            $this->fail('The promise should be rejected');
        } catch (RequestException $e) {
            $this->assertSame('An error was encountered while creating the response', $e->getMessage());
            $this->assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
            $this->assertInstanceOf(TransferStats::class, $stats);
            $this->assertSame($e, $stats->getHandlerErrorData());
            $this->assertNull($stats->getResponse());
        }
    }

    // Response Status Tests
    public function testResponseStatusCode(): void
    {
        $this->createTestFile('notfound', '<?php
            http_response_code(404);
            echo "Not Found";
        ');
        $handler = $this->createHandler('notfound.php');

        $request = new Request('GET', 'http://localhost/notfound.php');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $this->assertEquals(404, $response->getStatusCode());
        $this->assertEquals('Not Found', (string) $response->getBody());
    }

    public function testRedirectStatusCode(): void
    {
        $this->createTestFile('redirect', '<?php
            http_response_code(302);
            header("Location: /target.php");
        ');
        $handler = $this->createHandler('redirect.php');

        $request = new Request('GET', 'http://localhost/redirect.php');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertTrue($response->hasHeader('Location'));
    }

    public function testServerErrorStatusCode(): void
    {
        $this->createTestFile('error', '<?php
            http_response_code(500);
            echo "Internal Server Error";
        ');
        $handler = $this->createHandler('error.php');

        $request = new Request('GET', 'http://localhost/error.php');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $this->assertEquals(500, $response->getStatusCode());
    }

    // Content Type Tests
    public function testJsonContentTypeFromRequest(): void
    {
        $this->createTestFile('json_echo', '<?php
            $input = json_decode(file_get_contents("php://input"), true);
            echo json_encode(["received" => $input]);
        ');
        $handler = $this->createHandler('json_echo.php');

        $body = json_encode([
            'data' => 'test',
        ]);
        $request = new Request('POST', 'http://localhost/json_echo.php', [
            'Content-Type' => 'application/json',
        ], $body);

        $promise = ($handler)($request);
        $response = $promise->wait();

        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertEquals([
            'data' => 'test',
        ], $responseBody['received']);
    }

    // Response Headers Tests
    public function testResponseHeadersAreParsed(): void
    {
        $this->createTestFile('custom_headers', '<?php
            header("X-Custom-Header: CustomValue");
            header("Content-Type: application/json");
            echo "{}";
        ');
        $handler = $this->createHandler('custom_headers.php');

        $request = new Request('GET', 'http://localhost/custom_headers.php');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $this->assertTrue($response->hasHeader('X-Custom-Header'));
        $this->assertEquals('CustomValue', $response->getHeaderLine('X-Custom-Header'));
    }

    // SINK Option Tests
    public function testSinkToFilePath(): void
    {
        $this->createTestFile('content', '<?php echo "This is the response body content";');
        $handler = $this->createHandler('content.php');

        $sinkFile = $this->tempDir . '/sink_output.txt';

        $request = new Request('GET', 'http://localhost/content.php');
        $options = [
            RequestOptions::SINK => $sinkFile,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        $this->assertFileExists($sinkFile);
        $this->assertEquals('This is the response body content', file_get_contents($sinkFile));
        $this->assertEquals('This is the response body content', (string) $response->getBody());
    }

    public function testSinkToResource(): void
    {
        $this->createTestFile('content', '<?php echo "Resource sink test";');
        $handler = $this->createHandler('content.php');

        $sinkFile = $this->tempDir . '/resource_sink.txt';
        $resource = fopen($sinkFile, 'w+');

        $request = new Request('GET', 'http://localhost/content.php');
        $options = [
            RequestOptions::SINK => $resource,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        fclose($resource);

        $this->assertEquals('Resource sink test', file_get_contents($sinkFile));
    }

    public function testSinkToStream(): void
    {
        $this->createTestFile('content', '<?php echo "Stream sink test";');
        $handler = $this->createHandler('content.php');

        $stream = Utils::streamFor(fopen('php://temp', 'r+'));

        $request = new Request('GET', 'http://localhost/content.php');
        $options = [
            RequestOptions::SINK => $stream,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        $this->assertSame('Stream sink test', (string) $stream);
        $this->assertSame($stream, $response->getBody());
    }

    // Decode Content Tests
    public function testDecodeContentWithGzipEncoding(): void
    {
        $originalContent = 'This is the original uncompressed content for gzip test';
        $gzippedContent = gzencode($originalContent);

        $this->createTestFile('gzip', '<?php
            header("Content-Encoding: gzip");
            header("Content-Length: " . strlen($GLOBALS["gzipped"]));
            echo $GLOBALS["gzipped"];
        ');

        // We need to pass the gzipped content via a different approach
        // Create a file that outputs pre-gzipped content
        $gzipFile = $this->testDocumentRoot . '/gzip_response.php';
        file_put_contents($gzipFile, '<?php
            header("Content-Encoding: gzip");
            $content = gzencode("This is the original uncompressed content for gzip test");
            header("Content-Length: " . strlen($content));
            echo $content;
        ');

        $handler = $this->createHandler('gzip_response.php');

        $request = new Request('GET', 'http://localhost/gzip_response.php');
        $options = [
            RequestOptions::DECODE_CONTENT => true,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        // Content should be decoded
        $this->assertEquals($originalContent, (string) $response->getBody());
        // Original encoding should be preserved in x-encoded-content-encoding
        $this->assertTrue($response->hasHeader('x-encoded-content-encoding'));
        $this->assertEquals('gzip', $response->getHeaderLine('x-encoded-content-encoding'));
        // Content-Encoding header should be removed
        $this->assertFalse($response->hasHeader('Content-Encoding'));
    }

    public function testDecodeContentWithDeflateEncoding(): void
    {
        $originalContent = 'This is deflate compressed content';

        $deflateFile = $this->testDocumentRoot . '/deflate_response.php';
        // Note: gzcompress() produces zlib-wrapped data which is what most servers
        // actually send for Content-Encoding: deflate (despite the name)
        file_put_contents($deflateFile, '<?php
            header("Content-Encoding: deflate");
            $content = gzcompress("This is deflate compressed content");
            header("Content-Length: " . strlen($content));
            echo $content;
        ');

        $handler = $this->createHandler('deflate_response.php');

        $request = new Request('GET', 'http://localhost/deflate_response.php');
        $options = [
            RequestOptions::DECODE_CONTENT => true,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        $this->assertEquals($originalContent, (string) $response->getBody());
        $this->assertTrue($response->hasHeader('x-encoded-content-encoding'));
        $this->assertEquals('deflate', $response->getHeaderLine('x-encoded-content-encoding'));
    }

    public function testDecodeContentKeepsTheWholeCompressibleBody(): void
    {
        // Compresses far below its size: the encoded Content-Length must not
        // cap the decoded body
        $this->createTestFile('index', '<?php
            $content = gzencode(str_repeat("a", 50000));
            header("Content-Encoding: gzip");
            header("Content-Length: " . strlen($content));
            echo $content;
        ');
        $handler = $this->createHandler('index.php');

        $response = ($handler)(new Request('GET', 'http://localhost/'), [
            RequestOptions::DECODE_CONTENT => true,
        ])->wait();

        $this->assertSame(str_repeat('a', 50000), (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame((string) strlen((string) gzencode(str_repeat('a', 50000))), $response->getHeaderLine('x-encoded-content-length'));
    }

    public function testDecodeContentDisabledReturnsRawContent(): void
    {
        $gzipFile = $this->testDocumentRoot . '/gzip_raw.php';
        file_put_contents($gzipFile, '<?php
            header("Content-Encoding: gzip");
            $content = gzencode("Original content");
            echo $content;
        ');

        $handler = $this->createHandler('gzip_raw.php');

        $request = new Request('GET', 'http://localhost/gzip_raw.php');
        $options = [
            RequestOptions::DECODE_CONTENT => false,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        $this->assertSame('Original content', gzdecode((string) $response->getBody()));
        // Content-Encoding header should still be present
        $this->assertTrue($response->hasHeader('Content-Encoding'));
        $this->assertEquals('gzip', $response->getHeaderLine('Content-Encoding'));
    }

    public function testDecodeContentWithNoEncodingPassesThrough(): void
    {
        $this->createTestFile('plain', '<?php echo "Plain unencoded content";');
        $handler = $this->createHandler('plain.php');

        $request = new Request('GET', 'http://localhost/plain.php');
        $options = [
            RequestOptions::DECODE_CONTENT => true,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        $this->assertEquals('Plain unencoded content', (string) $response->getBody());
        $this->assertFalse($response->hasHeader('x-encoded-content-encoding'));
    }

    public function testDecodeContentWithUnsupportedEncodingPassesThrough(): void
    {
        $brFile = $this->testDocumentRoot . '/brotli.php';
        file_put_contents($brFile, '<?php
            header("Content-Encoding: br");
            echo "Some content with br encoding header";
        ');

        $handler = $this->createHandler('brotli.php');

        $request = new Request('GET', 'http://localhost/brotli.php');
        $options = [
            RequestOptions::DECODE_CONTENT => true,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        // Content should pass through unchanged for unsupported encodings
        $this->assertEquals('Some content with br encoding header', (string) $response->getBody());
        // Content-Encoding should still be present (not decoded)
        $this->assertTrue($response->hasHeader('Content-Encoding'));
        $this->assertEquals('br', $response->getHeaderLine('Content-Encoding'));
    }

    public function testDecodeContentUpdatesContentLength(): void
    {
        $originalContent = 'Short';
        $compressedLength = strlen(gzencode($originalContent));

        $gzipFile = $this->testDocumentRoot . '/gzip_length.php';
        file_put_contents($gzipFile, '<?php
            header("Content-Encoding: gzip");
            $content = gzencode("Short");
            header("Content-Length: " . strlen($content));
            echo $content;
        ');

        $handler = $this->createHandler('gzip_length.php');

        $request = new Request('GET', 'http://localhost/gzip_length.php');
        $options = [
            RequestOptions::DECODE_CONTENT => true,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        // x-encoded-content-length should have the original compressed length
        $this->assertTrue($response->hasHeader('x-encoded-content-length'));
        $this->assertEquals((string) $compressedLength, $response->getHeaderLine('x-encoded-content-length'));
    }

    // Empty Options Tests
    public function testEmptyOptionsArray(): void
    {
        $this->createTestFile('index', '<?php echo "Hello World";');
        $handler = $this->createHandler('index.php');

        $request = new Request('GET', 'http://localhost/');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('Hello World', (string) $response->getBody());
    }

    public function testNoOptionsProvided(): void
    {
        $this->createTestFile('index', '<?php echo "Hello World";');
        $handler = $this->createHandler('index.php');

        $request = new Request('GET', 'http://localhost/');
        $promise = ($handler)($request);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
    }

    // HEAD Request Tests
    public function testHeadRequest(): void
    {
        $this->createTestFile('head_test', '<?php echo "This body should not be returned for HEAD";');
        $handler = $this->createHandler('head_test.php');

        $request = new Request('HEAD', 'http://localhost/head_test.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function noBodyStatusProvider(): iterable
    {
        yield '204' => ['GET', 204];
        yield '304' => ['GET', 304];
        yield 'HEAD' => ['HEAD', 200];
    }

    #[DataProvider('noBodyStatusProvider')]
    public function testResponseWithoutBodyDoesNotTouchTheSink(string $method, int $statusCode): void
    {
        $this->createTestFile('index', '<?php http_response_code(' . $statusCode . '); echo "ignored";');
        $handler = $this->createHandler('index.php');

        $sinkPath = $this->tempDir . '/existing_sink.txt';
        file_put_contents($sinkPath, 'previous content');

        $response = ($handler)(new Request($method, 'http://localhost/'), [
            RequestOptions::SINK => $sinkPath,
        ])->wait();

        $this->assertSame($statusCode, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
        $this->assertSame('previous content', file_get_contents($sinkPath));
    }

    public function testHeadRequestWithHeaders(): void
    {
        $this->createTestFile('head_headers', '<?php
            header("X-Custom-Header: test-value");
            header("Content-Type: application/json");
            echo "Body content";
        ');
        $handler = $this->createHandler('head_headers.php');

        $request = new Request('HEAD', 'http://localhost/head_headers.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertTrue($response->hasHeader('X-Custom-Header'));
        $this->assertEquals('test-value', $response->getHeaderLine('X-Custom-Header'));
    }

    // Content-Length Tests
    public function testGetRequestDoesNotAddContentLength(): void
    {
        $this->createTestFile('get_cl', '<?php
            // Output the received Content-Length header (or "none")
            echo isset($_SERVER["CONTENT_LENGTH"]) ? $_SERVER["CONTENT_LENGTH"] : "none";
        ');
        $handler = $this->createHandler('get_cl.php');

        $request = new Request('GET', 'http://localhost/get_cl.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        // GET requests should not have Content-Length
        $body = (string) $response->getBody();
        $this->assertEquals('none', $body);
    }

    // Sink Edge Cases Tests
    public function testSinkToNonExistentFilePath(): void
    {
        $this->createTestFile('sink_content', '<?php echo "Content for new file";');
        $handler = $this->createHandler('sink_content.php');

        $sinkPath = $this->testDocumentRoot . '/new_sink_file.txt';
        // Ensure file doesn't exist
        if (file_exists($sinkPath)) {
            unlink($sinkPath);
        }

        $request = new Request('GET', 'http://localhost/sink_content.php');
        $options = [
            RequestOptions::SINK => $sinkPath,
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        // File should be created
        $this->assertFileExists($sinkPath);
        $this->assertEquals('Content for new file', file_get_contents($sinkPath));
    }

    public function testASinkInAMissingDirectoryIsRefusedBeforeTheScriptRuns(): void
    {
        $this->createTestFile('index', '<?php touch(dirname(__DIR__) . "/called");');

        $reason = $this->getRejection(new Request('POST', 'http://localhost/'), [
            RequestOptions::SINK => $this->tempDir . '/missing/sink',
        ]);

        $this->assertSame(RequestException::class, $reason::class);
        $this->assertSame(sprintf('Directory %1$s/missing does not exist for sink value of %1$s/missing/sink', $this->tempDir), $reason->getMessage());
        $this->assertFileDoesNotExist($this->tempDir . '/called');
    }

    // on_stats Error Callback Tests
    public function testOnStatsInvokedOnException(): void
    {
        // The client throws for a document root that doesn't exist
        $handler = new CliHandler(new Client($this->tempDir . '/missing-root'));

        $statsReceived = [];
        $request = new Request('GET', 'http://localhost/');
        $options = [
            RequestOptions::ON_STATS => function (TransferStats $stats) use (&$statsReceived): void {
                $statsReceived[] = $stats;
            },
        ];

        $reason = ($handler)($request, $options)->otherwise(static fn (\Throwable $e): \Throwable => $e)->wait();

        $this->assertInstanceOf(RequestException::class, $reason);
        $this->assertSame(
            sprintf('The document root "%s/missing-root" does not exist or is not a directory.', $this->tempDir),
            $reason->getMessage()
        );
        $this->assertCount(1, $statsReceived);
        $this->assertSame($reason, $statsReceived[0]->getHandlerErrorData());
        $this->assertSame($request, $statsReceived[0]->getRequest());
        $this->assertNull($statsReceived[0]->getResponse());
    }

    // on_headers Callback Order Test
    public function testOnHeadersCalledBeforeSinkWrite(): void
    {
        $this->createTestFile('headers_order', '<?php
            header("X-Test-Header: order-test");
            echo "Body content for sink";
        ');
        $handler = $this->createHandler('headers_order.php');

        $sinkPath = $this->testDocumentRoot . '/headers_order_sink.txt';
        $headersReceived = null;
        $sinkExistedDuringCallback = null;

        $request = new Request('GET', 'http://localhost/headers_order.php');
        $options = [
            RequestOptions::SINK => $sinkPath,
            RequestOptions::ON_HEADERS => function ($response) use ($sinkPath, &$headersReceived, &$sinkExistedDuringCallback): void {
                $headersReceived = $response->getHeaders();
                // Check if sink file exists during callback
                $sinkExistedDuringCallback = file_exists($sinkPath);
            },
        ];

        // Clean up any existing sink file
        if (file_exists($sinkPath)) {
            unlink($sinkPath);
        }

        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        // on_headers should have been called
        $this->assertNotNull($headersReceived);
        $this->assertFalse($sinkExistedDuringCallback);
        $this->assertArrayHasKey('X-Test-Header', $headersReceived);

        // Sink file should exist after request completes
        $this->assertFileExists($sinkPath);
    }

    // DELETE Request Test
    public function testDeleteRequest(): void
    {
        $this->createTestFile('delete_test', '<?php
            echo "Method: " . $_SERVER["REQUEST_METHOD"];
        ');
        $handler = $this->createHandler('delete_test.php');

        $request = new Request('DELETE', 'http://localhost/delete_test.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('Method: DELETE', (string) $response->getBody());
    }

    // PATCH Request Test
    public function testPatchRequest(): void
    {
        $this->createTestFile('patch_test', '<?php
            echo "Method: " . $_SERVER["REQUEST_METHOD"];
            echo " Body: " . file_get_contents("php://input");
        ');
        $handler = $this->createHandler('patch_test.php');

        $request = new Request('PATCH', 'http://localhost/patch_test.php', [], 'patch data');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString('Method: PATCH', (string) $response->getBody());
        $this->assertStringContainsString('Body: patch data', (string) $response->getBody());
    }

    // OPTIONS Request Test
    public function testOptionsRequest(): void
    {
        $this->createTestFile('options_test', '<?php
            header("Allow: GET, POST, OPTIONS");
            echo "Method: " . $_SERVER["REQUEST_METHOD"];
        ');
        $handler = $this->createHandler('options_test.php');

        $request = new Request('OPTIONS', 'http://localhost/options_test.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('Method: OPTIONS', (string) $response->getBody());
    }

    // Protocol Version and Reason Phrase Tests
    public function testResponseHasProtocolVersion(): void
    {
        $this->createTestFile('version', '<?php echo "OK";');
        $handler = $this->createHandler('version.php');

        $request = new Request('GET', 'http://localhost/version.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals('1.1', $response->getProtocolVersion());
    }

    public function testResponseHasReasonPhrase(): void
    {
        $this->createTestFile('reason', '<?php echo "OK";');
        $handler = $this->createHandler('reason.php');

        $request = new Request('GET', 'http://localhost/reason.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals('OK', $response->getReasonPhrase());
    }

    public function testResponseReasonPhraseForDifferentStatusCodes(): void
    {
        $testCases = [
            [201, 'Created'],
            [204, 'No Content'],
            [301, 'Moved Permanently'],
            [404, 'Not Found'],
            [500, 'Internal Server Error'],
        ];

        foreach ($testCases as [$statusCode, $expectedReason]) {
            $this->createTestFile("status_{$statusCode}", "<?php http_response_code({$statusCode});");
            $handler = $this->createHandler("status_{$statusCode}.php");

            $request = new Request('GET', 'http://localhost/status_' . $statusCode . '.php');
            $promise = ($handler)($request, []);
            $response = $promise->wait();

            $this->assertEquals($statusCode, $response->getStatusCode());
            $this->assertEquals($expectedReason, $response->getReasonPhrase());
        }
    }

    // Protocol Version Tests
    #[TestWith(['2'])]
    #[TestWith(['2.0'])]
    #[TestWith(['3'])]
    #[TestWith(['3.0'])]
    public function testAnswersInHttp11ToALaterVersion(string $version): void
    {
        $this->createTestFile('index', '<?php echo $_SERVER["SERVER_PROTOCOL"];');

        // What cURL does with a server that has no other version
        $response = $this->createHandler()(new Request('GET', 'http://localhost/', version: $version), [])->wait();

        $this->assertSame(['1.1', 'HTTP/1.1'], [$response->getProtocolVersion(), (string) $response->getBody()]);
    }

    public function testRejectsAVersionThatDoesNotExist(): void
    {
        $handler = $this->createHandler();

        try {
            ($handler)(new Request('GET', 'http://localhost/', version: '4.0'), []);
            $this->fail('An unsupported protocol version should throw');
        } catch (RequestException $e) {
            $this->assertSame('HTTP/4.0 is not supported by the CLI handler.', $e->getMessage());
            // Not a network failure, so retry deciders do not retry it
            $this->assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }
    }

    public function testAcceptsHttp10(): void
    {
        $this->createTestFile('http10', '<?php echo "OK";');
        $handler = $this->createHandler('http10.php');

        $request = new Request('GET', 'http://localhost/http10.php');
        $request = $request->withProtocolVersion('1.0');

        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
    }

    // Expect Header Tests
    public function testExpectHeaderIsRemoved(): void
    {
        $this->createTestFile('expect', '<?php
            echo isset($_SERVER["HTTP_EXPECT"]) ? "Expect: " . $_SERVER["HTTP_EXPECT"] : "No Expect header";
        ');
        $handler = $this->createHandler('expect.php');

        $request = new Request('PUT', 'http://localhost/expect.php', [
            'Expect' => '100-continue',
        ], 'body');

        $promise = ($handler)($request, []);
        $response = $promise->wait();

        // Expect header should be removed by the handler
        $this->assertEquals('No Expect header', (string) $response->getBody());
    }

    // Stream Option Tests
    public function testStreamOptionIgnoresTheSink(): void
    {
        $this->createTestFile('stream_opt', '<?php echo "Streaming content";');
        $handler = $this->createHandler('stream_opt.php');

        $request = new Request('GET', 'http://localhost/stream_opt.php');
        $options = [
            RequestOptions::STREAM => true,
            RequestOptions::SINK => $this->tempDir . '/missing/sink',
        ];
        $promise = ($handler)($request, $options);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('Streaming content', (string) $response->getBody());
    }

    // Default Sink Tests
    public function testDefaultDrainToPhpTemp(): void
    {
        $this->createTestFile('drain', '<?php echo "Content to drain";');
        $handler = $this->createHandler('drain.php');

        $request = new Request('GET', 'http://localhost/drain.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        // Body should be readable multiple times (drained to php://temp)
        $body1 = (string) $response->getBody();
        $response->getBody()->rewind();
        $body2 = (string) $response->getBody();

        $this->assertEquals('Content to drain', $body1);
        $this->assertEquals($body1, $body2);
    }

    public function testDefaultSinkIsRewoundAfterDrain(): void
    {
        $this->createTestFile('drain', '<?php echo "Content to drain";');
        $handler = $this->createHandler('drain.php');

        $response = ($handler)(new Request('GET', 'http://localhost/drain.php'))->wait();

        // getContents() reads from the current position, unlike a string cast
        $this->assertSame('Content to drain', $response->getBody()->getContents());
    }

    public function testDrainWithContentLengthKeepsTheWholeBody(): void
    {
        $this->createTestFile('content_length', '<?php
            header("Content-Length: 16");
            echo "Content to drain";
        ');
        $handler = $this->createHandler('content_length.php');

        $response = ($handler)(new Request('GET', 'http://localhost/content_length.php'))->wait();

        $this->assertSame('16', $response->getHeaderLine('Content-Length'));
        $this->assertSame('Content to drain', (string) $response->getBody());
    }

    // HEAD Request Tests (no drain)
    public function testHeadRequestSkipsDrain(): void
    {
        $this->createTestFile('head_drain', '<?php
            header("X-Test: value");
            echo "This should not be processed for HEAD";
        ');
        $handler = $this->createHandler('head_drain.php');

        $request = new Request('HEAD', 'http://localhost/head_drain.php');
        $promise = ($handler)($request, []);
        $response = $promise->wait();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertTrue($response->hasHeader('X-Test'));
    }

    /**
     * As the handlers of Guzzle: GuzzleHttp\Client and its middlewares have put these options in the request before.
     */
    public function testTheOptionsThatAreAlreadyInTheRequestAreIgnored(): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["REQUEST_URI"], $_COOKIE, $_SERVER["HTTP_X_A"], file_get_contents("php://input"), $_SERVER["HTTP_AUTHORIZATION"] ?? null]);');
        $handler = $this->createHandler();

        $response = $handler(new Request('POST', 'http://localhost/', [
            'X-A' => 'request',
        ], 'body'), [
            RequestOptions::QUERY => 'a=1',
            RequestOptions::HEADERS => [
                'X-A' => 'option',
            ],
            RequestOptions::COOKIES => [
                'a' => '1',
            ],
            RequestOptions::AUTH => ['user', 'password'],
            RequestOptions::FORM_PARAMS => [
                'a' => '1',
            ],
            RequestOptions::JSON => [],
            'unknown' => new \stdClass(),
        ])->wait();

        $this->assertSame('["\/",[],"request","body",null]', (string) $response->getBody());
    }

    public function testTheWholeBodyIsSentEvenWhenItWasRead(): void
    {
        $this->createTestFile('index', '<?php echo file_get_contents("php://input");');
        $body = Utils::streamFor('contents');
        $body->read(3);

        $response = $this->createHandler()(new Request('POST', 'http://localhost/', [], $body))->wait();

        $this->assertSame('contents', (string) $response->getBody());
    }

    public function testABodyThatFailsIsNotSent(): void
    {
        $this->createTestFile('index', '<?php echo file_get_contents("php://input");');
        $error = new \RuntimeException('The body failed');
        $isFirst = true;
        $body = FnStream::decorate(Utils::streamFor('contents'), [
            'read' => static function () use (&$isFirst, $error): string {
                if ($isFirst) {
                    $isFirst = false;

                    return 'cont';
                }

                throw $error;
            },
        ]);

        $reason = $this->getRejection(new Request('POST', 'http://localhost/', [], $body));

        $this->assertSame(RequestException::class, $reason::class);
        $this->assertSame('The body failed', $reason->getMessage());
        $this->assertSame($error, $reason->getPrevious());
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideTimeouts')]
    public function testTimeout(string $script, array $options, string $class, ?string $body): void
    {
        $this->createTestFile('index', $script . ' sleep(30);');
        $stats = null;

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'), $options + [
            RequestOptions::ON_STATS => static function (TransferStats $transferStats) use (&$stats): void {
                $stats = $transferStats;
            },
        ]);

        if (! class_exists(ResponseException::class)) {
            // Guzzle 7 has a single exception for all of them
            $this->assertSame(ConnectException::class, $reason::class);
        } else {
            $this->assertSame($class, $reason::class);
            $this->assertSame($body, $reason instanceof ResponseException ? (string) $reason->getResponse()->getBody() : null);
        }

        $this->assertInstanceOf(TransferStats::class, $stats);
        $this->assertSame($reason, $stats->getHandlerErrorData());
        $this->assertSame($body !== null, $stats->hasResponse());
        $this->assertSame($body === null ? '' : 'message', $stats->getHandlerStat('error_output'));
        $this->assertGreaterThan(0.5, $stats->getTransferTime());
        $this->assertLessThan(25, $stats->getTransferTime());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, ?string}>
     */
    public static function provideTimeouts(): iterable
    {
        $part = '<?php file_put_contents("php://stderr", "message"); echo "part"; while (ob_get_level() > 0) { ob_end_flush(); } flush();';

        yield 'before the headers' => ['<?php', [
            RequestOptions::TIMEOUT => 0.5,
        ], NetworkTimeoutException::class, null];
        // Long enough for PHP to start and to send the first part
        yield 'after the headers' => [$part, [
            RequestOptions::TIMEOUT => 5,
        ], ResponseTimeoutException::class, 'part'];
        yield 'silence of a streamed response' => [$part, [
            RequestOptions::STREAM => true,
            RequestOptions::READ_TIMEOUT => 3,
        ], ResponseTimeoutException::class, 'part'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([[
        RequestOptions::TIMEOUT => 0,
    ]])]
    #[TestWith([[
        RequestOptions::STREAM => true,
        RequestOptions::READ_TIMEOUT => 0,
    ]])]
    // cURL doesn't have this limit, only the handler for the streamed responses does
    #[TestWith([[
        RequestOptions::READ_TIMEOUT => 0.1,
    ]])]
    public function testNoTimeout(array $options): void
    {
        $this->createTestFile('index', '<?php sleep(1); echo "OK";');

        $response = $this->createHandler()(new Request('GET', 'http://localhost/'), $options)->wait();

        $this->assertSame('OK', (string) $response->getBody());
    }

    public function testInvalidTimeout(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'), [
            RequestOptions::TIMEOUT => -1,
        ]);

        $this->assertInstanceOf(RequestException::class, $reason);
        $this->assertInstanceOf(\InvalidArgumentException::class, $reason->getPrevious());
    }

    public function testPhpThatDoesNotExist(): void
    {
        $this->createTestFile('index', '<?php echo "OK";');
        $handler = new CliHandler(new Client($this->testDocumentRoot, server: new BuiltInServer($this->tempDir . '/no-php-here')));

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'), handler: $handler);

        // The script has not run, a retry changes nothing twice
        $this->assertSame(ConnectException::class, $reason::class);
        $this->assertInstanceOf(TransportException::class, $reason->getPrevious());
    }

    public function testResponseThatIsCutOff(): void
    {
        $this->createTestFile('index', '<?php header("Content-Length: 10"); echo "short";');

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'));

        $this->assertSame(class_exists(ResponseTransferException::class) ? ResponseTransferException::class : RequestException::class, $reason::class);
        $this->assertSame('short', (string) $reason->getResponse()?->getBody());
    }

    public function testResponseWithInvalidHeaders(): void
    {
        $this->createTestFile('index', '<?php header("Bad(Name): x");');

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'));

        $this->assertSame(class_exists(NetworkException::class) ? NetworkException::class : ConnectException::class, $reason::class);
    }

    #[TestWith(['gzip', 'gzencode($body)'])]
    #[TestWith(['GZIP', 'gzencode($body)'])]
    #[TestWith(['x-gzip', 'gzencode($body)'])]
    #[TestWith(['deflate', 'gzcompress($body)'])]
    #[TestWith(['deflate', 'gzdeflate($body)'])]
    public function testABodyIsDecodedWhileItArrives(string $encoding, string $code): void
    {
        $body = bin2hex(random_bytes(100_000));
        $this->createTestFile('index', sprintf('<?php $body = "%s"; header("content-encoding: %s"); echo %s;', $body, $encoding, $code));

        $response = $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::DECODE_CONTENT => true,
            RequestOptions::SINK => $this->tempDir . '/sink',
        ])->wait();

        $this->assertStringEqualsFile($this->tempDir . '/sink', $body);
        $this->assertSame([$encoding], $response->getHeader('x-encoded-content-encoding'));
        $this->assertFalse($response->hasHeader('Content-Encoding'));
        $this->assertFalse($response->hasHeader('x-encoded-content-length'));
    }

    #[TestWith(['echo "not gzip data";', ''])]
    #[TestWith(['echo substr(gzencode("first"), 0, -4);', 'first'])]
    #[TestWith(['echo gzencode("first") . gzencode("second");', 'first'])]
    #[TestWith(['echo gzencode("first"); ob_get_level() && ob_flush(); flush(); usleep(200000); echo gzencode("second");', 'first'])]
    #[TestWith(['echo gzencode("first") . str_repeat(gzencode("second"), 500);', 'first'])]
    public function testABodyThatCanNotBeDecoded(string $code, string $body): void
    {
        $this->createTestFile('index', '<?php header("Content-Encoding: gzip"); ' . $code);

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'), [
            RequestOptions::DECODE_CONTENT => true,
        ]);

        $this->assertSame(class_exists(ResponseTransferException::class) ? ResponseTransferException::class : RequestException::class, $reason::class);
        $this->assertSame($body, (string) $reason->getResponse()?->getBody());
    }

    /**
     * 20 MB in 20 KB: they would fill the memory if they were decoded at once.
     */
    public function testABodyIsDecodedInSmallParts(): void
    {
        $this->createTestFile('index', '<?php header("Content-Encoding: gzip"); echo gzencode(str_repeat("a", 20_000_000));');
        $sizes = [];

        $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::DECODE_CONTENT => true,
            RequestOptions::SINK => FnStream::decorate(Utils::streamFor(''), [
                'write' => static function (string $data) use (&$sizes): int {
                    return $sizes[] = strlen($data);
                },
            ]),
        ])->wait();

        $this->assertSame(20_000_000, array_sum($sizes));
        $this->assertLessThan(2_000_000, max($sizes));
    }

    public function testAnEmptyBodyIsNotDecoded(): void
    {
        $this->createTestFile('index', '<?php header("Content-Encoding: gzip");');

        $response = $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::DECODE_CONTENT => true,
        ])->wait();

        $this->assertSame('', (string) $response->getBody());
    }

    public function testAnEmptyBodyEmptiesTheSink(): void
    {
        $this->createTestFile('index', '<?php');
        file_put_contents($this->tempDir . '/sink', 'previous content');

        $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::SINK => $this->tempDir . '/sink',
        ])->wait();

        $this->assertStringEqualsFile($this->tempDir . '/sink', '');
    }

    public function testTheResourceOfTheCallerStaysOpen(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $sink = fopen('php://temp', 'w+');
        $this->assertIsResource($sink);
        fwrite($sink, 'before ');

        $response = $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::SINK => $sink,
        ])->wait();

        $this->assertSame('before body', $response->getBody()->getContents());
        unset($response);
        $this->assertIsResource($sink);
        fclose($sink);
    }

    public function testASinkThatIsFull(): void
    {
        $this->createTestFile('index', '<?php echo "body";');

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'), [
            RequestOptions::SINK => FnStream::decorate(Utils::streamFor(''), [
                'write' => static fn (string $data): int => strlen($data) - 1,
            ]),
        ]);

        $this->assertInstanceOf(RequestException::class, $reason);
        $this->assertSame('Unable to write to stream', $reason->getMessage());
        $this->assertSame(200, $reason->getResponse()?->getStatusCode());
    }

    public function testASinkThatIsNotSeekable(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $written = '';

        $response = $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::SINK => FnStream::decorate(Utils::streamFor(''), [
                'isSeekable' => static fn (): bool => false,
                'rewind' => static fn () => throw new \RuntimeException('Not seekable'),
                'write' => static function (string $data) use (&$written): int {
                    $written .= $data;

                    return strlen($data);
                },
            ]),
        ])->wait();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('body', $written);
    }

    public function testProgress(): void
    {
        $this->createTestFile('index', '<?php header("Content-Length: 300000"); echo str_repeat("a", 300000);');
        $calls = [];

        $this->createHandler()(new Request('POST', 'http://localhost/', [], 'body'), [
            RequestOptions::PROGRESS => static function (int ...$sizes) use (&$calls): void {
                $calls[] = $sizes;
            },
        ])->wait();

        $this->assertSame([300_000, 0, 4, 4], $calls[0]);
        $this->assertSame([300_000, 300_000, 4, 4], end($calls));
        $this->assertGreaterThan(2, count($calls));
    }

    /**
     * The size that arrives, not the one of the decoded body.
     */
    public function testProgressOfAnEncodedBody(): void
    {
        $body = (string) gzencode(str_repeat('a', 1000));
        $this->createTestFile('index', '<?php header("Content-Encoding: gzip"); header("Content-Length: ' . strlen($body) . '"); echo gzencode(str_repeat("a", 1000));');
        $calls = [];

        $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::DECODE_CONTENT => true,
            RequestOptions::PROGRESS => static function (int ...$sizes) use (&$calls): void {
                $calls[] = $sizes;
            },
        ])->wait();

        $this->assertSame([strlen($body), strlen($body), 0, 0], end($calls));
    }

    public function testProgressExceptionRejectsPromise(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $error = new \Error('Not an Exception');

        $reason = $this->getRejection(new Request('GET', 'http://localhost/'), [
            RequestOptions::PROGRESS => static fn () => throw $error,
        ]);

        if (! class_exists(ResponseException::class)) {
            // With Guzzle 7, cURL doesn't catch it
            $this->assertSame($error, $reason);

            return;
        }

        $this->assertInstanceOf(ResponseException::class, $reason);
        $this->assertSame('An error was encountered during the progress event', $reason->getMessage());
        $this->assertSame($error, $reason->getPrevious());
    }

    public function testProgressCanAbortTheRequest(): void
    {
        $this->createTestFile('index', '<?php echo "body";');
        $promise = $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::PROGRESS => static fn (int $downloadSize, int $downloaded): bool => $downloaded > 0,
        ]);

        if (class_exists(ResponseException::class)) {
            $this->expectException(ResponseException::class);
            $this->expectExceptionMessage('The transfer was aborted by the progress callback');
        }

        // Guzzle 7 ignores what the callback returns
        $this->assertSame('body', (string) $promise->wait()->getBody());
    }

    public function testReasonPhraseOfTheScript(): void
    {
        $this->createTestFile('index', '<?php header("HTTP/1.1 200 All good");');

        $reasonPhrase = $statsResponse = null;

        $response = $this->createHandler()(new Request('GET', 'http://localhost/'), [
            RequestOptions::ON_HEADERS => static function (ResponseInterface $response) use (&$reasonPhrase): void {
                $reasonPhrase = $response->getReasonPhrase();
            },
            RequestOptions::ON_STATS => static function (TransferStats $stats) use (&$statsResponse): void {
                $statsResponse = $stats->getResponse();
            },
        ])->wait();

        $this->assertSame('All good', $response->getReasonPhrase());
        $this->assertSame('All good', $reasonPhrase);
        $this->assertSame($response, $statsResponse);
    }

    /**
     * Many large downloads would fill the memory, or the disk, until PHP looks for the cycles.
     */
    #[TestWith(['echo "body";'])]
    #[TestWith(['header("Content-Length: 10"); echo "short";'])]
    public function testNothingKeepsTheBodyAfterTheEnd(string $code): void
    {
        $this->createTestFile('index', '<?php ' . $code);
        // The arguments that an exception keeps are not the subject
        $ignoreArgs = (string) ini_set('zend.exception_ignore_args', '1');
        $sink = Utils::streamFor('');
        $reference = \WeakReference::create($sink);
        $handler = $this->createHandler();
        gc_collect_cycles();
        gc_disable();

        try {
            $promise = $handler(new Request('GET', 'http://localhost/'), [
                RequestOptions::SINK => $sink,
            ]);
            $promise->wait(false);
            $this->assertNotSame(PromiseInterface::PENDING, $promise->getState());
            unset($promise, $sink);

            $this->assertNull($reference->get());
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
            gc_enable();
        }
    }

    /**
     * Some hosts disable a function that the server needs. The request is over before it starts: there is nothing to wait for.
     */
    public function testTellsWhichFunctionIsMissing(): void
    {
        $this->createTestFile('index', '');
        $code = <<<'PHP'
            require $argv[1];
            $handler = new n5s\HttpCli\Bridge\Guzzle\CliHandler(new n5s\HttpCli\Client($argv[2]));
            try {
                $handler(new GuzzleHttp\Psr7\Request('GET', 'http://localhost/'))->wait();
            } catch (GuzzleHttp\Exception\ConnectException $e) {
                echo $e->getMessage();
            }
            PHP;
        $process = new Process([PHP_BINARY, '-d', 'disable_functions=usleep', '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php', $this->testDocumentRoot]);
        $process->run();

        $this->assertSame('The server needs the function usleep(), which is disabled.', $process->getOutput());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function getRejection(Request $request, array $options = [], ?CliHandler $handler = null): \Throwable
    {
        $promise = ($handler ?? $this->createHandler())($request, $options);

        // The handler never throws what makes a request fail
        $this->assertSame(PromiseInterface::PENDING, $promise->getState());

        $reason = $promise->then(fn () => $this->fail('The promise should be rejected'), static fn (\Throwable $e): \Throwable => $e)->wait();
        $this->assertInstanceOf(\Throwable::class, $reason);

        return $reason;
    }

    private function createHandler(string $file = 'index.php'): CliHandler
    {
        return new CliHandler(new Client($this->testDocumentRoot, $file));
    }
}
