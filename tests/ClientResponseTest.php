<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use __PHP_Incomplete_Class;
use ErrorException;
use n5s\HttpCli\Client;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/**
 * The status, the headers and the session of a script, whatever way it ends.
 */
final class ClientResponseTest extends AbstractHttpCliTestCase
{
    public function testNothingThatTheScriptPrintsChangesTheResponse(): void
    {
        $response = $this->runScript('
            register_shutdown_function(function (): void {
                echo "HTTP/1.1 418 I\'m a teapot\r\nX-Forged: yes\r\n\r\n";
            });
            http_response_code(201);
            header("X-Real: yes");
            echo "body";
        ');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['X-Real: yes', 'Content-type: text/html; charset=UTF-8'], $response->getHeaders());
        $this->assertSame([], $response->getSession());
        $this->assertSame("bodyHTTP/1.1 418 I'm a teapot\r\nX-Forged: yes\r\n\r\n", $response->getContent());
    }

    public function testOutputCallbackThatStripsHtmlCommentsKeepsStatusAndHeaders(): void
    {
        $response = $this->runScript('
            ob_start(fn (string $buffer): string => (string) preg_replace("/<!--.*?-->/s", "", $buffer));
            http_response_code(404);
            header("X-Custom: kept");
            echo "<p>hi</p><!-- comment -->";
        ');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertContains('X-Custom: kept', $response->getHeaders());
        $this->assertSame('<p>hi</p>', $response->getContent());
    }

    public function testSessionObjectsAreNotInstantiatedInTheCallingProcess(): void
    {
        $session = $this->runScript('
            session_start();
            $_SESSION["object"] = new ArrayObject(["a" => 1]);
            $_SESSION["scalar"] = "value";
        ')->getSession();

        $this->assertIsArray($session);
        $this->assertSame('value', $session['scalar']);
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $session['object']);
    }

    public function testSessionObjectsSurviveARoundTripToTheNextRequest(): void
    {
        $first = $this->runScript('session_start(); $_SESSION["object"] = new ArrayObject(["a" => 1]);');
        $second = $this->runScript(
            'session_start(); echo get_class($_SESSION["object"]), ":", $_SESSION["object"]["a"];',
            new RequestOptions(session: $first->getSession() ?? []),
        );

        $this->assertSame('ArrayObject:1', $second->getContent());
    }

    /**
     * Unlike an object, PHP can't read an enum without its class.
     */
    public function testAnEnumThatTheCallingProcessCanNotLoadEmptiesTheSessionOnly(): void
    {
        $response = $this->runScript('enum RoleOfTheScript { case Admin; } session_start(); $_SESSION["role"] = RoleOfTheScript::Admin; http_response_code(201); header("X-Kept: yes"); echo "page";');

        $this->assertSame([201, 'page', []], [$response->getStatusCode(), $response->getContent(), $response->getSession()]);
        $this->assertContains('X-Kept: yes', $response->getHeaders());
    }

    /**
     * PHP looks for the class of the enum in the calling process, whose code can then throw anything.
     */
    #[TestWith(['autoloader'])]
    #[TestWith(['error handler'])]
    public function testAnEnumThatMakesTheCallingProcessThrowEmptiesTheSessionOnly(string $thrower): void
    {
        $this->createTestFile('index', '<?php enum RoleOfTheScript { case Admin; } session_start(); $_SESSION["role"] = RoleOfTheScript::Admin; echo "page";');
        $autoloader = static fn (string $class): never => throw new RuntimeException($class . ' is unknown');
        $thrower === 'autoloader'
            ? spl_autoload_register($autoloader)
            // Without a look at error_reporting(), so for what is silenced too
            : set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level));

        try {
            $response = (new Client($this->testDocumentRoot))->start(new Request('GET', '/'), new TransferOptions(session: []));
            // With a limit, the request would never end otherwise
            $isTerminated = $response->wait(30.0);
        } finally {
            $thrower === 'autoloader' ? spl_autoload_unregister($autoloader) : restore_error_handler();
        }

        $this->assertTrue($isTerminated);
        $this->assertSame(['page', []], [$response->getResponse()->getContent(), $response->getResponse()->getSession()]);
    }

    public function testASessionThatIsNoLongerThereIsEmpty(): void
    {
        $this->createTestFile('index', '<?php session_start(); $_SESSION["a"] = 1; session_write_close(); unlink(ini_get("upload_tmp_dir") . "/session"); echo "page";');
        // Without a look at error_reporting(), so for what is silenced too
        set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level));

        try {
            $response = (new Client($this->testDocumentRoot))->request('GET', '/');
        } finally {
            restore_error_handler();
        }

        $this->assertSame(['page', []], [$response->getContent(), $response->getSession()]);
    }

    #[DataProvider('fatalErrorProvider')]
    public function testAFatalErrorReturns500AndKeepsTheHeaders(string $code): void
    {
        $response = $this->runScript('header("X-Kept: yes"); echo "partial"; ' . $code . ' echo "not reached";');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertContains('X-Kept: yes', $response->getHeaders());
        $this->assertStringNotContainsString('not reached', $response->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fatalErrorProvider(): iterable
    {
        yield 'memory exhausted' => ['ini_set("memory_limit", "16M"); str_repeat("x", 64 * 1024 * 1024);'];
        yield 'memory exhausted by small allocations' => ['ini_set("memory_limit", "8M"); $rows = []; while (true) { $rows[] = [count($rows)]; }'];
        yield 'compile error' => ['eval("break;");'];
        yield 'user error' => ['@trigger_error("boom", E_USER_ERROR);'];
        yield 'uncaught exception' => ['throw new Exception("boom");'];
        yield 'undefined function' => ['undefined_function();'];
    }

    public function testASyntaxErrorReturns500AndGoesToTheErrorOutput(): void
    {
        $response = $this->runScript('echo "a" echo "b";');

        $this->assertSame([500, ''], [$response->getStatusCode(), $response->getContent()]);
        $this->assertStringContainsString('syntax error', $response->getErrorOutput());
    }

    public function testAFatalErrorKeepsTheStatusSetByTheScript(): void
    {
        $this->assertSame(404, $this->runScript('http_response_code(404); eval("break;");')->getStatusCode());
    }

    public function testTheExceptionHandlerOfTheScriptAnswers(): void
    {
        $response = $this->runScript('
            set_exception_handler(function (Throwable $e): void { http_response_code(503); echo $e->getMessage(); });
            throw new Exception("boom");
        ');

        $this->assertSame([503, 'boom'], [$response->getStatusCode(), $response->getContent()]);
    }

    public function testShutdownFunctionsSeeThe500OfAFatalError(): void
    {
        $response = $this->runScript('register_shutdown_function(function (): void { echo http_response_code(); }); eval("break;");');

        $this->assertSame('500', $response->getContent());
    }

    #[DataProvider('errorDuringShutdownProvider')]
    public function testAnErrorDuringShutdownReturns500AndKeepsTheHeaders(string $code): void
    {
        $response = $this->runScript('header("X-Kept: yes"); ' . $code . ' echo "body";');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertContains('X-Kept: yes', $response->getHeaders());
        $this->assertSame('body', $response->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function errorDuringShutdownProvider(): iterable
    {
        yield 'shutdown function' => ['register_shutdown_function(function (): void { eval("break;"); });'];
        yield 'shutdown function, uncaught exception' => ['register_shutdown_function(function (): void { throw new Exception("boom"); });'];
        yield 'destructor' => ['$object = new class { public function __destruct() { eval("break;"); } };'];
    }

    #[DataProvider('endProvider')]
    public function testAScriptThatEndsWithoutAFatalErrorKeepsIts200(string $code): void
    {
        $this->assertSame(200, $this->runScript($code)->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endProvider(): iterable
    {
        yield 'warning' => ['@trigger_error("careful", E_USER_WARNING);'];
        yield 'user error handled by the script' => ['set_error_handler(fn (): bool => true); trigger_error("boom", E_USER_ERROR);'];
        yield 'caught syntax error' => ['try { eval("a b c"); } catch (ParseError) {}'];
        // The exit code of a fatal error
        yield 'exit(255)' => ['exit(255);'];
        yield 'exit(255) in a shutdown function' => ['register_shutdown_function(function (): void { exit(255); });'];
        yield 'exit in a destructor' => ['$object = new class { public function __destruct() { exit(); } };'];
    }

    #[DataProvider('shutdownStageProvider')]
    public function testStatusAndHeadersSetDuringShutdownAreKept(string $stage): void
    {
        $response = $this->runScript('
            header("X-Kept: yes");
            header("X-Removed: yes");
            ' . sprintf($stage, 'http_response_code(503); header("Content-Type: application/json"); header_remove("X-Removed");'));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['X-Kept: yes', 'Content-Type: application/json'], $response->getHeaders());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shutdownStageProvider(): iterable
    {
        yield 'shutdown function' => ['register_shutdown_function(function (): void { %s });'];
        yield 'destructor' => ['$object = new class { public function __destruct() { %s } };'];
        yield 'output callback' => ['ob_start(function (string $buffer): string { %s return $buffer; });'];
    }

    /**
     * @param array<string, mixed> $expectedSession
     */
    #[DataProvider('sessionDuringShutdownProvider')]
    public function testSessionIsHandedBackAsTheShutdownFunctionsLeaveIt(string $code, array $expectedSession): void
    {
        $response = $this->runScript($code);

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

    public function testASessionThatCanNotBeSerializedReturns500(): void
    {
        $response = $this->runScript('session_start(); $_SESSION["callback"] = fn (): int => 1;');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([], $response->getSession());
        $this->assertStringContainsString("Serialization of 'Closure' is not allowed", $response->getErrorOutput());
    }

    /**
     * What the prepare() method of a Symfony response does when it has no body.
     */
    public function testTheScriptCanDisableTheDefaultContentType(): void
    {
        $this->assertSame([], $this->runScript('ini_set("default_mimetype", ""); http_response_code(204);')->getHeaders());
    }

    private function runScript(string $code, ?RequestOptions $options = null): Response
    {
        $this->createTestFile('index', '<?php ' . $code);

        // Without a buffer, the first output sends the headers: nothing can change the status after it
        $server = new BuiltInServer(phpOptions: ['-d', 'expose_php=0', '-d', 'output_buffering=4096']);

        return (new Client($this->testDocumentRoot, server: $server))->request('GET', 'http://localhost/', $options);
    }
}
