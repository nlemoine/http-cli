<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use __PHP_Incomplete_Class;
use n5s\HttpCli\Client;
use n5s\HttpCli\RequestOptions;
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
        $this->createTestFile('index', '<?php echo "index";');
        $pattern = sys_get_temp_dir() . '/http_cli_metadata_*';
        $before = glob($pattern);

        (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/index.php');

        $this->assertSame($before, glob($pattern));
    }
}
