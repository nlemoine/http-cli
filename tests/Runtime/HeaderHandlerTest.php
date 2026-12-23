<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Runtime;

use n5s\HttpCli\Runtime\HeaderHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * Tests for HeaderHandler
 */
class HeaderHandlerTest extends TestCase
{
    private HeaderHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        HeaderHandler::resetInstance();
        $this->handler = new HeaderHandler();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        HeaderHandler::resetInstance();
        ini_restore('default_mimetype');
        ini_restore('default_charset');
    }

    public function testStartsWithDefaultResponseCode(): void
    {
        $this->assertSame(200, $this->handler->http_response_code());
    }

    public function testSetsAndGetsResponseCode(): void
    {
        $previous = $this->handler->http_response_code(404);

        $this->assertSame(200, $previous);
        $this->assertSame(404, $this->handler->http_response_code());
    }

    public function testRejectsInvalidResponseCodes(): void
    {
        $result = @$this->handler->http_response_code(99);
        $this->assertFalse($result);

        $result = @$this->handler->http_response_code(600);
        $this->assertFalse($result);
    }

    public function testResponseCodeDoesNotReplaceTheStatusOfAFatalError(): void
    {
        $this->handler->sendFatalErrorStatus();
        $this->assertSame(500, $this->handler->http_response_code(503));

        $this->assertSame(503, $this->handler->http_response_code());
        $this->assertSame(500, $this->handler->getResponseStatus());
    }

    public function testFatalErrorKeepsTheDefaultContentTypeWhateverTheResponseCode(): void
    {
        ini_set('default_mimetype', 'text/html');
        ini_set('default_charset', 'UTF-8');

        $this->handler->sendFatalErrorStatus();
        $this->handler->http_response_code(304);

        $this->assertSame(['Content-Type: text/html; charset=UTF-8'], $this->handler->getResponseHeaders());
    }

    /**
     * @param callable(HeaderHandler): void $setStatus
     */
    #[DataProvider('statusSetByHeaderProvider')]
    public function testHeaderReplacesTheStatusOfAFatalError(callable $setStatus): void
    {
        $this->handler->sendFatalErrorStatus();
        $setStatus($this->handler);

        $this->assertSame(503, $this->handler->getResponseStatus());
    }

    /**
     * @return iterable<string, array{callable(HeaderHandler): void}>
     */
    public static function statusSetByHeaderProvider(): iterable
    {
        yield 'status line' => [
            static fn (HeaderHandler $handler) => $handler->header('HTTP/1.1 503 Service Unavailable'),
        ];
        yield 'header with a status' => [
            static fn (HeaderHandler $handler) => $handler->header('Retry-After: 60', true, 503),
        ];
    }

    /**
     * @param callable(HeaderHandler): mixed $use
     * @param list<string> $expectedHeaders
     */
    #[DataProvider('useProvider')]
    public function testCompletesTheHeadersBeforeTheyAreUsed(callable $use, array $expectedHeaders): void
    {
        $isCalled = false;
        $this->handler->beforeUse(function () use (&$isCalled): void {
            // The added header is a use too
            if (! $isCalled) {
                $isCalled = true;
                $this->handler->header('X-Added: 1');
            }
        });

        $use($this->handler);

        $this->assertTrue($isCalled);
        $this->assertSame($expectedHeaders, $this->handler->headers_list());
    }

    /**
     * @return iterable<string, array{callable(HeaderHandler): mixed, list<string>}>
     */
    public static function useProvider(): iterable
    {
        yield 'header' => [
            static fn (HeaderHandler $handler) => $handler->header('X-Custom: value'),
            ['X-Added: 1', 'X-Custom: value'],
        ];
        yield 'removed header' => [
            static fn (HeaderHandler $handler) => $handler->header_remove('X-Added'),
            [],
        ];
        yield 'list' => [
            static fn (HeaderHandler $handler) => $handler->headers_list(),
            ['X-Added: 1'],
        ];
        yield 'response' => [
            static fn (HeaderHandler $handler) => $handler->getResponseHeaders(),
            ['X-Added: 1'],
        ];
    }

    public function testReplacesOnlyTheSessionCookie(): void
    {
        $this->handler->header('Set-Cookie: app=old', false);
        $this->handler->header('Set-Cookie: app2=kept', false);
        $this->handler->header('X-Custom: app=kept');

        $this->handler->replaceSessionCookie('app', 'app=new; path=/');

        $this->assertSame(
            ['Set-Cookie: app2=kept', 'X-Custom: app=kept', 'Set-Cookie: app=new; path=/'],
            $this->handler->headers_list()
        );
    }

    /**
     * @param callable(HeaderHandler): void $change
     */
    #[DataProvider('changeProvider')]
    public function testTellsWhenTheResponseChanges(callable $change, int $expectedCalls): void
    {
        $calls = 0;
        $this->handler->onChange(function () use (&$calls): void {
            $calls++;
        });

        $change($this->handler);

        $this->assertSame($expectedCalls, $calls);
    }

    /**
     * @return iterable<string, array{callable(HeaderHandler): void, int}>
     */
    public static function changeProvider(): iterable
    {
        yield 'header' => [
            static fn (HeaderHandler $handler) => $handler->header('X-Custom: value'),
            1,
        ];
        yield 'status line' => [
            static fn (HeaderHandler $handler) => $handler->header('HTTP/1.1 404 Not Found'),
            1,
        ];
        yield 'removed header' => [
            static fn (HeaderHandler $handler) => $handler->header_remove('X-Custom'),
            1,
        ];
        yield 'response code' => [
            static fn (HeaderHandler $handler) => $handler->http_response_code(404),
            1,
        ];
        yield 'response code read' => [
            static fn (HeaderHandler $handler) => $handler->http_response_code(),
            0,
        ];
        yield 'fatal error' => [
            static fn (HeaderHandler $handler) => $handler->sendFatalErrorStatus(),
            1,
        ];
    }

    public function testStartsWithEmptyHeadersList(): void
    {
        $this->assertSame([], $this->handler->headers_list());
    }

    public function testAddsHeaders(): void
    {
        $this->handler->header('Content-Type: application/json');

        $this->assertSame(['Content-Type: application/json'], $this->handler->headers_list());
    }

    public function testReplacesHeadersByDefault(): void
    {
        $this->handler->header('Content-Type: text/html');
        $this->handler->header('Content-Type: application/json');

        $this->assertSame(['Content-Type: application/json'], $this->handler->headers_list());
    }

    public function testAppendsHeadersWhenReplaceIsFalse(): void
    {
        $this->handler->header('Set-Cookie: foo=bar', false);
        $this->handler->header('Set-Cookie: baz=qux', false);

        $this->assertSame([
            'Set-Cookie: foo=bar',
            'Set-Cookie: baz=qux',
        ], $this->handler->headers_list());
    }

    public function testHandlesCaseInsensitiveHeaderReplacement(): void
    {
        $this->handler->header('content-type: text/html');
        $this->handler->header('Content-Type: application/json');

        $this->assertSame(['Content-Type: application/json'], $this->handler->headers_list());
    }

    public function testSetsResponseCodeViaHeaderThirdParameter(): void
    {
        $this->handler->header('X-Custom: value', true, 201);

        $this->assertSame(201, $this->handler->http_response_code());
    }

    public function testParsesHttpStatusLine(): void
    {
        $this->handler->header('HTTP/1.1 404 Not Found');

        $this->assertSame(404, $this->handler->http_response_code());
    }

    public function testSetsRedirectCodeForLocationHeader(): void
    {
        $this->handler->header('Location: https://example.com');

        $this->assertSame(302, $this->handler->http_response_code());
    }

    public function testDoesNotChangeNon200CodeForLocationHeader(): void
    {
        $this->handler->http_response_code(301);
        $this->handler->header('Location: https://example.com');

        $this->assertSame(301, $this->handler->http_response_code());
    }

    public function testRemovesSpecificHeader(): void
    {
        $this->handler->header('Content-Type: application/json');
        $this->handler->header('X-Custom: value');
        $this->handler->header_remove('Content-Type');

        $this->assertSame(['X-Custom: value'], $this->handler->headers_list());
    }

    public function testRemovesAllHeaders(): void
    {
        $this->handler->header('Content-Type: application/json');
        $this->handler->header('X-Custom: value');
        $this->handler->header_remove();

        $this->assertSame([], $this->handler->headers_list());
    }

    public function testRemovesHeadersCaseInsensitively(): void
    {
        $this->handler->header('Content-Type: application/json');
        $this->handler->header_remove('content-type');

        $this->assertSame([], $this->handler->headers_list());
    }

    public function testReportsHeadersNotSentInitially(): void
    {
        $this->assertFalse($this->handler->headers_sent());
    }

    public function testRejectsHeadersWithNewlines(): void
    {
        @$this->handler->header("Content-Type: text/html\r\nX-Injected: bad");

        $this->assertSame([], $this->handler->headers_list());
    }

    public function testRejectsHeadersWithNullBytes(): void
    {
        @$this->handler->header("Content-Type: text/html\0X-Injected: bad");

        $this->assertSame([], $this->handler->headers_list());
    }

    public function testIgnoresHeadersWithoutColon(): void
    {
        $this->handler->header('InvalidHeaderWithoutColon');

        $this->assertSame([], $this->handler->headers_list());
    }

    public function testIgnoresHeadersWithEmptyName(): void
    {
        $this->handler->header(': value');

        $this->assertSame([], $this->handler->headers_list());
    }

    public function testIgnoresHeaderNamesWithSpaces(): void
    {
        $this->handler->header('Invalid Header: value');

        $this->assertSame([], $this->handler->headers_list());
    }

    public function testConvertsToString(): void
    {
        $this->handler->http_response_code(201);
        $this->handler->header('Content-Type: application/json');

        $string = (string) $this->handler;

        $this->assertStringContainsString('HTTP/1.1 201 Created', $string);
        $this->assertStringContainsString('Content-Type: application/json', $string);
    }

    public function testUsesCorrectStatusTexts(): void
    {
        $this->handler->http_response_code(418);
        $string = (string) $this->handler;

        $this->assertStringContainsString("418 I'm a teapot", $string);
    }

    public function testHandlesUnknownStatusCodes(): void
    {
        $this->handler->http_response_code(599);
        $string = (string) $this->handler;

        $this->assertStringContainsString('599 Unknown', $string);
    }

    public function testOutputsHeadersOnce(): void
    {
        $reflection = new ReflectionClass($this->handler);
        $property = $reflection->getProperty('headersOutputted');

        $this->assertFalse($property->getValue($this->handler));

        ob_start();
        $this->handler->outputHeaders();
        ob_end_clean();

        $this->assertTrue($property->getValue($this->handler));
    }

    public function testDoesNotOutputHeadersTwice(): void
    {
        $this->handler->header('X-Test: first');

        ob_start();
        $this->handler->outputHeaders();
        ob_end_clean();

        @$this->handler->header('X-Test: second');

        $this->assertSame(['X-Test: first'], $this->handler->headers_list());
    }

    public function testProvidesStaticInstance(): void
    {
        $instance = HeaderHandler::getInstance();

        $this->assertInstanceOf(HeaderHandler::class, $instance);
    }

    public function testChecksIfInstanceExists(): void
    {
        $this->assertTrue(HeaderHandler::hasInstance());

        HeaderHandler::resetInstance();

        $this->assertFalse(HeaderHandler::hasInstance());
    }

    public function testHandlesEmergencyHeaderOutput(): void
    {
        $reflection = new ReflectionClass($this->handler);
        $property = $reflection->getProperty('headersOutputted');

        $this->assertFalse($property->getValue($this->handler));

        ob_start();
        $this->handler->emergencyHeaderOutput();
        ob_end_clean();

        $this->assertTrue($property->getValue($this->handler));
    }

    public function testBuildsHeaderString(): void
    {
        $this->handler->http_response_code(200);
        $this->handler->header('Content-Type: text/plain');
        $this->handler->header('X-Custom: test');

        $headerString = $this->handler->buildHeaderString();

        $this->assertStringContainsString('HTTP/1.1 200 OK', $headerString);
        $this->assertStringContainsString('Content-Type: text/plain', $headerString);
        $this->assertStringContainsString('X-Custom: test', $headerString);
    }

    /**
     * The expected values are what PHP sends under its built-in server and php-cgi.
     *
     * @param callable(HeaderHandler): void $script
     * @param list<string> $expected
     */
    #[DataProvider('contentTypeProvider')]
    public function testContentTypeFollowsPhp(callable $script, array $expected): void
    {
        ini_set('default_mimetype', 'text/html');
        ini_set('default_charset', 'UTF-8');

        $script($this->handler);

        $this->assertSame($expected, $this->handler->getResponseHeaders());
    }

    /**
     * @return iterable<string, array{callable(HeaderHandler): void, list<string>}>
     */
    public static function contentTypeProvider(): iterable
    {
        yield 'nothing sent' => [
            static function (): void {
            },
            ['Content-Type: text/html; charset=UTF-8'],
        ];
        yield 'added after the other headers' => [
            static fn (HeaderHandler $handler) => $handler->header('X-Test: 1'),
            ['X-Test: 1', 'Content-Type: text/html; charset=UTF-8'],
        ];
        yield 'another type' => [
            static fn (HeaderHandler $handler) => $handler->header('content-type: application/json'),
            ['content-type: application/json'],
        ];
        yield 'text type without charset' => [
            static fn (HeaderHandler $handler) => $handler->header('Content-Type: text/plain'),
            ['Content-Type: text/plain;charset=UTF-8'],
        ];
        yield 'text type with a charset' => [
            static fn (HeaderHandler $handler) => $handler->header('Content-Type: text/plain; charset=ISO-8859-1'),
            ['Content-Type: text/plain; charset=ISO-8859-1'],
        ];
        yield 'uppercase type, compared as is by PHP' => [
            static fn (HeaderHandler $handler) => $handler->header('Content-Type: TEXT/plain'),
            ['Content-Type: TEXT/plain'],
        ];
        yield 'uppercase charset parameter, compared as is by PHP' => [
            static fn (HeaderHandler $handler) => $handler->header('Content-Type: text/plain; CHARSET=ISO-8859-1'),
            ['Content-Type: text/plain; CHARSET=ISO-8859-1;charset=UTF-8'],
        ];
        yield 'text type in a parameter only' => [
            static fn (HeaderHandler $handler) => $handler->header('Content-Type: application/json; profile=text/x'),
            ['Content-Type: application/json; profile=text/x'],
        ];
        yield 'removed after being set' => [
            static function (HeaderHandler $handler): void {
                $handler->header('Content-Type: text/plain');
                $handler->header_remove('Content-Type');
            },
            [],
        ];
        yield 'all headers removed after being set' => [
            static function (HeaderHandler $handler): void {
                $handler->header('Content-Type: text/plain');
                $handler->header_remove();
            },
            [],
        ];
        yield 'removed without being set' => [
            static fn (HeaderHandler $handler) => $handler->header_remove('Content-Type'),
            ['Content-Type: text/html; charset=UTF-8'],
        ];
        yield '204' => [
            static fn (HeaderHandler $handler) => $handler->http_response_code(204),
            ['Content-Type: text/html; charset=UTF-8'],
        ];
        yield '304' => [
            static fn (HeaderHandler $handler) => $handler->http_response_code(304),
            [],
        ];
        yield 'default_mimetype empty' => [
            static fn () => ini_set('default_mimetype', ''),
            [],
        ];
        yield 'default_mimetype not a text type' => [
            static fn () => ini_set('default_mimetype', 'application/json'),
            ['Content-Type: application/json'],
        ];
        yield 'default_mimetype in uppercase' => [
            static fn () => ini_set('default_mimetype', 'TEXT/plain'),
            ['Content-Type: TEXT/plain; charset=UTF-8'],
        ];
        yield 'default_charset empty' => [
            static fn () => ini_set('default_charset', ''),
            ['Content-Type: text/html'],
        ];
        yield 'default_charset empty, text type sent' => [
            static function (HeaderHandler $handler): void {
                ini_set('default_charset', '');
                $handler->header('Content-Type: text/plain');
            },
            ['Content-Type: text/plain'],
        ];
        yield 'default_charset changed after the header' => [
            static function (HeaderHandler $handler): void {
                $handler->header('Content-Type: text/plain');
                ini_set('default_charset', 'ISO-8859-1');
            },
            ['Content-Type: text/plain;charset=UTF-8'],
        ];
    }

    public function testDefaultContentTypeIsNotInTheListTheScriptSees(): void
    {
        $this->assertSame([], $this->handler->headers_list());
    }

    public function testProvidesStaticReasonPhrase(): void
    {
        $this->assertSame('OK', HeaderHandler::getReasonPhrase(200));
        $this->assertSame('Not Found', HeaderHandler::getReasonPhrase(404));
        $this->assertSame('Internal Server Error', HeaderHandler::getReasonPhrase(500));
        $this->assertSame('Unknown', HeaderHandler::getReasonPhrase(999));
    }

    public function testHandlesFinalCleanup(): void
    {
        $level = ob_get_level();
        ob_start();
        ob_start();
        echo 'buffered';

        $this->expectOutputString('buffered');
        $this->handler->finalCleanup();

        // The buffers opened since the handler was created are flushed, the others stay open
        $this->assertSame($level, ob_get_level());
    }

    public function testThrowsWhenGettingInstanceBeforeInit(): void
    {
        HeaderHandler::resetInstance();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Header handler not initialized');

        HeaderHandler::getInstance();
    }

    public function testBuildsExactHeaderString(): void
    {
        $this->handler->http_response_code(201);
        $this->handler->header('Content-Type: application/json');
        $this->handler->header('X-Custom: test');

        $this->assertSame(
            'HTTP/1.1 201 Created' . PHP_EOL
            . 'Content-Type: application/json' . PHP_EOL
            . 'X-Custom: test' . PHP_EOL
            . PHP_EOL,
            $this->handler->buildHeaderString()
        );
    }

    public function testWarnsWhenAddingHeaderAfterHeadersWereSent(): void
    {
        $this->handler->header('X-Test: first');
        ob_start();
        $this->handler->outputHeaders();
        ob_end_clean();

        $warnings = $this->captureWarnings(fn () => $this->handler->header('X-Late: value'));

        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('Cannot modify header information - headers already sent', $warnings[0]);
        $this->assertStringContainsString(' (output started at ', $warnings[0]);
        $this->assertSame(['X-Test: first'], $this->handler->headers_list());
    }

    public function testWarnsOnHeaderWithCarriageReturnOnly(): void
    {
        $warnings = $this->captureWarnings(fn () => $this->handler->header("X-Test: a\rX-Injected: bad"));

        $this->assertSame(['Header may not contain more than a single header, new line detected'], $warnings);
        $this->assertSame([], $this->handler->headers_list());
    }

    public function testParsesLowercaseHttpStatusLine(): void
    {
        $this->handler->header('http/1.1 404 Not Found');

        $this->assertSame(404, $this->handler->http_response_code());
    }

    public function testIgnoresStatusLineInsideHeaderValue(): void
    {
        $this->handler->header('X-Foo: HTTP/1.1 500 Oops');

        $this->assertSame(200, $this->handler->http_response_code());
        $this->assertSame(['X-Foo: HTTP/1.1 500 Oops'], $this->handler->headers_list());
    }

    public function testParsesHeaderWithoutSpaceAfterColon(): void
    {
        $this->handler->header('X-A:b');

        $this->assertSame(['X-A: b'], $this->handler->headers_list());
    }

    public function testKeepsHeadersListIndexedAfterReplacement(): void
    {
        $this->handler->header('X-A: 1');
        $this->handler->header('X-B: 2');
        $this->handler->header('X-A: 3');

        $this->assertSame(['X-B: 2', 'X-A: 3'], $this->handler->headers_list());
    }

    public function testAcceptsLowestValidResponseCode(): void
    {
        $previous = $this->handler->http_response_code(100);

        $this->assertSame(200, $previous);
        $this->assertSame(100, $this->handler->http_response_code());
    }

    public function testWarnsOnInvalidResponseCode(): void
    {
        $warnings = $this->captureWarnings(fn () => $this->handler->http_response_code(99));

        $this->assertSame(['Invalid response code 99'], $warnings);
        $this->assertSame(200, $this->handler->http_response_code());
    }

    /**
     * Run $callback and return the E_USER_WARNING messages it triggered.
     *
     * @return list<string>
     */
    private function captureWarnings(callable $callback): array
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }
}
