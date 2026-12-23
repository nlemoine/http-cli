<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use __PHP_Incomplete_Class;
use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The status, headers and session come back from the child process through a channel of their own: nothing the script
 * prints can change them, and printing doesn't alter the body.
 */
final class ClientResponseMetadataTest extends AbstractHttpCliTestCase
{
    public function testMarkerPrintedByTheScriptDoesNotChangeTheResponse(): void
    {
        // What the previous in-band format looked like, printed during shutdown, so after anything the client prints
        $this->createTestFile('marker', '<?php
            register_shutdown_function(function (): void {
                echo "<!--HTTP_CLI_HEADERS:", base64_encode(serialize(["status" => 418, "headers" => ["X-Forged: yes"], "session" => ["forged" => true]])), "-->";
            });
            ini_set("default_mimetype", "");
            http_response_code(201);
            header("X-Real: yes");
            echo "body";
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/marker.php');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['X-Real: yes'], $response->getHeaders());
        $this->assertSame([], $response->getSession());
        $this->assertStringStartsWith('body<!--HTTP_CLI_HEADERS:', $response->getContent());
    }

    public function testOutputPrintedDuringShutdownIsKeptInTheBody(): void
    {
        $this->createTestFile('shutdown', '<?php
            register_shutdown_function(function (): void { echo "|tail"; });
            http_response_code(202);
            echo "body";
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/shutdown.php');

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('body|tail', $response->getContent());
    }

    public function testOutputCallbackThatStripsHtmlCommentsKeepsStatusAndHeaders(): void
    {
        $this->createTestFile('minify', '<?php
            ob_start(fn (string $buffer): string => (string) preg_replace("/<!--.*?-->/s", "", $buffer));
            ini_set("default_mimetype", "");
            http_response_code(404);
            header("X-Custom: kept");
            echo "<p>hi</p><!-- comment -->";
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/minify.php');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['X-Custom: kept'], $response->getHeaders());
        $this->assertSame('<p>hi</p>', $response->getContent());
    }

    public function testSessionObjectsAreNotInstantiatedInTheCallingProcess(): void
    {
        $this->createTestFile('session_object', '<?php
            session_start();
            $_SESSION["object"] = new ArrayObject(["a" => 1]);
            $_SESSION["scalar"] = "value";
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/session_object.php');

        $session = $response->getSession();
        $this->assertSame('value', $session['scalar']);
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $session['object']);
    }

    public function testSessionObjectsSurviveARoundTripToTheNextRequest(): void
    {
        $this->createTestFile('session_object', '<?php
            session_start();
            $_SESSION["object"] = new ArrayObject(["a" => 1]);
        ');
        $this->createTestFile('session_read', '<?php
            session_start();
            echo get_class($_SESSION["object"]), ":", $_SESSION["object"]["a"];
        ');

        $client = new Client($this->testDocumentRoot);
        $first = $client->request('GET', 'http://localhost/session_object.php');
        $second = $client->request('GET', 'http://localhost/session_read.php', new RequestOptions(session: $first->getSession()));

        $this->assertSame('ArrayObject:1', $second->getContent());
    }

    public function testSessionWithAnEnumTheCallingProcessCannotLoadKeepsTheStatusAndHeaders(): void
    {
        $this->createTestFile('session_enum', '<?php
            enum RoleOfTheScript { case Admin; }
            session_start();
            $_SESSION["role"] = RoleOfTheScript::Admin;
            http_response_code(201);
            header("X-Kept: yes");
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/session_enum.php');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertContains('X-Kept: yes', $response->getHeaders());
        $this->assertSame([], $response->getSession());
    }

    public function testScriptEndingWithoutHandingBackItsMetadataReturns500(): void
    {
        // A closure can't be serialized, so the shutdown function fails before writing the metadata
        $this->createTestFile('unserializable_session', '<?php
            session_start();
            $_SESSION["callback"] = fn (): int => 1;
            http_response_code(201);
            header("X-Lost: yes");
            echo "body";
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/unserializable_session.php');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([], $response->getHeaders());
        $this->assertStringStartsWith('body', $response->getContent());
    }

    #[DataProvider('fatalErrorProvider')]
    public function testFatalErrorReturns500AndKeepsHeaders(string $code, string $displayErrors): void
    {
        $this->createTestFile('fatal', '<?php
            ini_set("display_errors", "' . $displayErrors . '");
            ini_set("default_mimetype", "text/html");
            ini_set("default_charset", "UTF-8");
            header("X-Kept: yes");
            echo "partial";
            ' . $code . '
            echo "not reached";
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/fatal.php');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['X-Kept: yes', 'Content-Type: text/html; charset=UTF-8'], $response->getHeaders());
        $this->assertStringStartsWith('partial', $response->getContent());
        $this->assertStringNotContainsString('not reached', $response->getContent());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fatalErrorProvider(): iterable
    {
        $memory = 'ini_set("memory_limit", "16M"); str_repeat("x", 64 * 1024 * 1024);';

        yield 'memory exhausted' => [$memory, '0'];
        yield 'memory exhausted, errors displayed' => [$memory, '1'];
        yield 'memory exhausted by small allocations' => ['ini_set("memory_limit", "8M"); $rows = []; while (true) { $rows[] = [count($rows)]; }', '0'];
        yield 'compile error' => ['eval("break;");', '0'];
        yield 'user error' => ['@trigger_error("boom", E_USER_ERROR);', '0'];
        yield 'uncaught exception without handler' => ['restore_exception_handler(); throw new Exception("boom");', '0'];
    }

    public function testSyntaxErrorReturns500(): void
    {
        $this->createTestFile('syntax_error', '<?php echo "a" echo "b";');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/syntax_error.php');

        $this->assertSame(500, $response->getStatusCode());
    }

    public function testFatalErrorKeepsTheStatusSetByTheScript(): void
    {
        $this->createTestFile('fatal_404', '<?php
            http_response_code(404);
            ini_set("memory_limit", "16M");
            str_repeat("x", 64 * 1024 * 1024);
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/fatal_404.php');

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testShutdownFunctionsSeeThe500OfAFatalError(): void
    {
        $this->createTestFile('fatal_shutdown', '<?php
            ini_set("display_errors", "0");
            register_shutdown_function(function (): void { echo http_response_code(); });
            ini_set("memory_limit", "16M");
            str_repeat("x", 64 * 1024 * 1024);
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/fatal_shutdown.php');

        $this->assertSame('500', $response->getContent());
    }

    /**
     * @param list<string> $expectedHeaders
     */
    #[DataProvider('errorDuringShutdownProvider')]
    public function testErrorDuringShutdownReturns500AndKeepsHeaders(string $code, array $expectedHeaders): void
    {
        $this->createTestFile('late_error', '<?php
            ini_set("display_errors", "0");
            ini_set("default_mimetype", "text/html");
            ini_set("default_charset", "UTF-8");
            restore_exception_handler();
            header("X-Kept: yes");
            ' . $code . '
            echo "body";
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_error.php');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame($expectedHeaders, $response->getHeaders());
        $this->assertSame('body', $response->getContent());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function errorDuringShutdownProvider(): iterable
    {
        $headers = ['X-Kept: yes', 'Content-Type: text/html; charset=UTF-8'];
        $fatal = 'eval("break;");';
        $exception = 'throw new Exception("boom");';

        yield 'shutdown function' => [sprintf('register_shutdown_function(function (): void { %s });', $fatal), $headers];
        yield 'shutdown function, uncaught exception' => [sprintf('register_shutdown_function(function (): void { %s });', $exception), $headers];
        yield 'shutdown function, after a header' => [
            sprintf('register_shutdown_function(function (): void { header("X-Late: yes"); %s });', $fatal),
            ['X-Kept: yes', 'X-Late: yes', 'Content-Type: text/html; charset=UTF-8'],
        ];
        yield 'shutdown function registered by another one' => [
            sprintf('register_shutdown_function(function (): void { register_shutdown_function(function (): void { %s }); });', $fatal),
            $headers,
        ];
        yield 'shutdown function of a script that ended with exit(255)' => [
            sprintf('register_shutdown_function(function (): void { %s }); echo "body"; exit(255);', $fatal),
            $headers,
        ];
        yield 'destructor' => [sprintf('$object = new class { public function __destruct() { %s } };', $fatal), $headers];
        yield 'destructor, uncaught exception' => [sprintf('$object = new class { public function __destruct() { %s } };', $exception), $headers];
        // The place of the object freed last goes to the next one PHP creates, whose destructor then runs early
        yield 'destructor of an object created after some that are gone' => [
            sprintf('class Service { public static $instance; public function __destruct() { %s } } $gone = [new stdClass(), new stdClass(), new stdClass(), new stdClass()]; Service::$instance = new Service(); unset($gone);', $fatal),
            $headers,
        ];
    }

    public function testUncaughtExceptionDuringShutdownReturns500(): void
    {
        // Since PHP 8.3 the exception handler of the client gets it, as in the script
        $this->createTestFile('late_exception', '<?php
            register_shutdown_function(function (): void { throw new Exception("boom"); });
            header("X-Kept: yes");
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_exception.php');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertContains('X-Kept: yes', $response->getHeaders());
    }

    public function testFatalErrorDuringShutdownKeepsTheStatusSetByTheScript(): void
    {
        $this->createTestFile('late_fatal_404', '<?php
            register_shutdown_function(function (): void { http_response_code(404); eval("break;"); });
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_fatal_404.php');

        $this->assertSame(404, $response->getStatusCode());
    }

    #[DataProvider('exitDuringShutdownProvider')]
    public function testExitDuringShutdownIsNotAnError(string $code): void
    {
        $this->createTestFile('late_exit', '<?php ini_set("default_mimetype", ""); header("X-Kept: yes"); ' . $code);

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_exit.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['X-Kept: yes'], $response->getHeaders());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exitDuringShutdownProvider(): iterable
    {
        yield 'shutdown function' => ['register_shutdown_function(function (): void { exit(); });'];
        yield 'shutdown function, with the exit code of a fatal error' => ['register_shutdown_function(function (): void { exit(255); });'];
        yield 'destructor' => ['$object = new class { public function __destruct() { exit(); } };'];
        // PHP doesn't call the destructors left after this one
        yield 'destructor of an object that is not a global' => ['class Service { public static $instance; public function __destruct() { exit(); } } Service::$instance = new Service();'];
    }

    #[DataProvider('shutdownStageProvider')]
    public function testStatusAndHeadersSetDuringShutdownAreKept(string $stage): void
    {
        $this->createTestFile('late_headers', '<?php
            header("X-Kept: yes");
            header("X-Removed: yes");
            ' . sprintf($stage, 'http_response_code(503); header("Content-Type: application/json"); header_remove("X-Removed");') . '
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_headers.php');

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['X-Kept: yes', 'Content-Type: application/json'], $response->getHeaders());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shutdownStageProvider(): iterable
    {
        yield 'shutdown function' => ['register_shutdown_function(function (): void { %s });'];
        yield 'shutdown function registered by another one' => ['register_shutdown_function(function (): void { register_shutdown_function(function (): void { %s }); });'];
        yield 'shutdown function that exits' => ['register_shutdown_function(function (): void { %s exit(); });'];
        yield 'destructor' => ['$object = new class { public function __destruct() { %s } };'];
        yield 'output callback' => ['ob_start(function (string $buffer): string { %s return $buffer; });'];
    }

    public function testProcessForkedDuringShutdownDoesNotChangeTheResponse(): void
    {
        if (! \function_exists('pcntl_fork') || ! \function_exists('posix_kill')) {
            $this->markTestSkipped('Needs the pcntl and posix extensions');
        }

        // In an output callback, so that the parent doesn't hand its metadata back again after the child
        $this->createTestFile('late_fork', '<?php
            ini_set("default_mimetype", "");
            ob_start(function (string $buffer): string {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    header("X-Child: yes");
                    posix_kill(getmypid(), SIGKILL);
                }
                pcntl_waitpid($pid, $status);
                return $buffer;
            });
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_fork.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $response->getHeaders());
    }

    public function testDefaultContentTypeCanChangeDuringShutdown(): void
    {
        $this->createTestFile('late_default_type', '<?php
            register_shutdown_function(function (): void { ini_set("default_mimetype", "text/plain"); ini_set("default_charset", "UTF-8"); });
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_default_type.php');

        $this->assertSame(['Content-Type: text/plain; charset=UTF-8'], $response->getHeaders());
    }

    #[DataProvider('statusAfterAFatalErrorProvider')]
    public function testOnlyAHeaderReplacesThe500OfAFatalError(string $code, string $error, int $expectedStatus): void
    {
        $this->createTestFile('fatal_then_status', '<?php
            register_shutdown_function(function (): void { ' . $code . ' });
            ' . $error . '
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/fatal_then_status.php');

        $this->assertSame($expectedStatus, $response->getStatusCode());
    }

    /**
     * What PHP does under a web server: http_response_code() doesn't change the status line the error has set.
     *
     * @return iterable<string, array{string, string, int}>
     */
    public static function statusAfterAFatalErrorProvider(): iterable
    {
        foreach ([
            'fatal error' => 'eval("break;");',
            'uncaught exception' => 'throw new Exception("boom");',
        ] as $name => $error) {
            yield $name . ', http_response_code()' => ['http_response_code(503);', $error, 500];
            yield $name . ', status line' => ['header("HTTP/1.1 503 Service Unavailable");', $error, 503];
            yield $name . ', header with a status' => ['header("Retry-After: 60", true, 503);', $error, 503];
            yield $name . ', status line of a success' => ['header("HTTP/1.1 200 OK");', $error, 200];
            yield $name . ', redirect to an error page' => ['header("Location: /error");', $error, 302];
        }
    }

    /**
     * @param array<string, mixed> $expectedSession
     */
    #[DataProvider('sessionDuringShutdownProvider')]
    public function testSessionIsHandedBackAsTheShutdownFunctionsLeaveIt(string $code, array $expectedSession): void
    {
        $this->createTestFile('late_session', '<?php ' . $code);

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_session.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($expectedSession, $response->getSession());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function sessionDuringShutdownProvider(): iterable
    {
        yield 'changed' => ['session_start(); $_SESSION["a"] = 1; register_shutdown_function(function (): void { $_SESSION["b"] = 2; });', [
            'a' => 1,
            'b' => 2,
        ]];
        yield 'started' => ['register_shutdown_function(function (): void { session_start(); $_SESSION["a"] = 1; });', [
            'a' => 1,
        ]];
        // What session_register_shutdown() does, which Symfony calls
        yield 'closed' => ['session_start(); $_SESSION["a"] = 1; session_register_shutdown();', [
            'a' => 1,
        ]];
    }

    public function testSessionThatCannotBeSerializedAfterAShutdownFunctionReturns500(): void
    {
        $this->createTestFile('late_unserializable_session', '<?php
            session_start();
            register_shutdown_function(function (): void { $_SESSION["callback"] = fn (): int => 1; header("X-Late: yes"); });
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/late_unserializable_session.php');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([], $response->getSession());
    }

    #[DataProvider('nonFatalEndProvider')]
    public function testScriptEndingWithoutFatalErrorKeepsIts200(string $code): void
    {
        $this->createTestFile('non_fatal', '<?php ' . $code);

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/non_fatal.php');

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonFatalEndProvider(): iterable
    {
        yield 'warning' => ['@trigger_error("careful", E_USER_WARNING);'];
        // The exit code of a fatal error, so the exit code alone can't tell them apart
        yield 'exit(255)' => ['exit(255);'];
        yield 'user error handled by the script' => ['set_error_handler(fn (): bool => true); trigger_error("boom", E_USER_ERROR);'];
        yield 'caught syntax error' => ['try { eval("a b c"); } catch (ParseError) {}'];
    }

    public function testResponseWithoutContentTypeGetsTheDefaultOneOfPhp(): void
    {
        $this->createTestFile('default_type', '<?php
            ini_set("default_mimetype", "text/html");
            ini_set("default_charset", "ISO-8859-1");
            echo json_encode(headers_list());
        ');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/default_type.php');

        $this->assertSame(['Content-Type: text/html; charset=ISO-8859-1'], $response->getHeaders());
        $this->assertSame('[]', $response->getContent());
    }

    public function testScriptCanDisableTheDefaultContentType(): void
    {
        // What Symfony's Response::prepare() does for a response without a body
        $this->createTestFile('no_default_type', '<?php ini_set("default_mimetype", ""); http_response_code(204);');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/no_default_type.php');

        $this->assertSame([], $response->getHeaders());
    }

    public function testMetadataFileIsRemovedAfterTheRequest(): void
    {
        // Other processes write their own metadata files in the same folder: look for the one of this request
        $marker = uniqid('request-', true);
        $this->createTestFile('index', "<?php header('X-Marker: {$marker}');");

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/index.php');

        $this->assertContains("X-Marker: {$marker}", $response->getHeaders());

        $remaining = array_filter(
            glob(sys_get_temp_dir() . '/http_cli_metadata_*') ?: [],
            // Another process may remove its file in the meantime
            static fn (string $file): bool => str_contains((string) @file_get_contents($file), $marker),
        );
        $this->assertSame([], $remaining);
    }
}
