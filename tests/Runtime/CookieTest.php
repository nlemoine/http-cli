<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Runtime;

use n5s\HttpCli\Client;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * setcookie() and setrawcookie(), as the script calls them. The expected values are what php-cgi gives for the same
 * scripts.
 */
final class CookieTest extends AbstractHttpCliTestCase
{
    /**
     * @param list<string> $expectedCookies
     */
    #[DataProvider('cookieProvider')]
    public function testSendsCookies(string $code, array $expectedCookies): void
    {
        $response = $this->runScript($code);

        $this->assertSame('', $response->getContent());
        $this->assertSame($expectedCookies, $this->getCookies($response));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function cookieProvider(): iterable
    {
        yield 'value' => ['setcookie("a", "b");', ['a=b']];
        yield 'encoded value' => ['setcookie("a", "x y+z/=;,é~*");', ['a=x%20y%2Bz%2F%3D%3B%2C%C3%A9~%2A']];
        yield 'raw value' => ['setrawcookie("a", "x+z/=%C3é");', ['a=x+z/=%C3é']];
        yield 'value that looks empty' => ['setcookie("a", "0");', ['a=0']];
        yield 'arguments' => [
            'setcookie("a", "b", 0, "/p", "example.com", true, true);',
            ['a=b; path=/p; domain=example.com; secure; HttpOnly'],
        ];
        yield 'options' => [
            'setcookie("a", "b", ["expires" => 0, "Path" => "/p", "domain" => "example.com", "secure" => true, "HTTPOnly" => true, "samesite" => "Lax"]);',
            ['a=b; path=/p; domain=example.com; secure; HttpOnly; SameSite=Lax'],
        ];
        yield 'options of other types' => [
            'setrawcookie("a", "b", ["expires" => "0", "path" => null, "domain" => false, "secure" => "0", "httponly" => 1]);',
            ['a=b; HttpOnly'],
        ];
        yield 'named arguments' => ['setcookie("a", value: "b", httponly: true);', ['a=b; HttpOnly']];
        yield 'date in the past' => ['setcookie("a", "b", 1);', ['a=b; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0']];
        yield 'negative date' => ['setcookie("a", "b", -1);', ['a=b']];
        yield 'no value' => ['setcookie("a");', ['a=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0']];
        yield 'empty value' => [
            'setrawcookie("a", "", ["expires" => 4102444800, "path" => "/"]);',
            ['a=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0; path=/'],
        ];
        yield 'same name' => ['setcookie("a", "1"); setcookie("a", "2"); setcookie("a", "3", 0, "/p");', ['a=1', 'a=2', 'a=3; path=/p']];
        yield 'added to the header of the script' => [
            'header("Set-Cookie: h=1"); setcookie("a", "1"); header("Set-Cookie: h=2", false);',
            ['h=1', 'a=1', 'h=2'],
        ];
        yield 'replaced by the header of the script' => ['setcookie("a", "1"); setcookie("b", "1"); header("Set-Cookie: h=1");', ['h=1']];
        yield 'removed' => ['setcookie("a", "1"); header_remove("set-cookie"); setcookie("b", "1");', ['b=1']];
        yield 'during shutdown' => [
            'final class Last { public function __destruct() { setcookie("c", "1"); } } $last = new Last();
            register_shutdown_function(function () { setcookie("b", "1"); }); setcookie("a", "1");',
            ['a=1', 'b=1', 'c=1'],
        ];
        yield 'in an output callback' => ['ob_start(function ($buffer) { setcookie("b", "1"); return ""; }); setcookie("a", "1");', ['a=1', 'b=1']];
        yield 'function of the script with the same name' => [
            'namespace App; function setcookie() { \setcookie("app", "1"); } setcookie("a", "1");',
            ['app=1'],
        ];
    }

    public function testSendsTheDateAndTheAgeOfACookie(): void
    {
        $response = $this->runScript('setcookie("a", "b", 4102444800); setcookie("b", "b", ["expires" => 4102444800]); setcookie("a", "b", 253402300799);');

        $cookies = $this->getCookies($response);
        $this->assertCount(3, $cookies);
        $maxAge = 4102444800 - time();

        foreach (['a', 'b'] as $index => $name) {
            $this->assertSame(1, preg_match('/^' . $name . '=b; expires=Fri, 01 Jan 2100 00:00:00 GMT; Max-Age=(\d+)$/', $cookies[$index], $matches));
            $this->assertEqualsWithDelta($maxAge, (int) $matches[1], 30);
        }

        $this->assertStringStartsWith('a=b; expires=Fri, 31 Dec 9999 23:59:59 GMT; Max-Age=', $cookies[2]);
    }

    #[DataProvider('refusedCookieProvider')]
    public function testRefusesACookieAsPhpDoes(string $call, string $expectedError): void
    {
        $response = $this->runScript("try { {$call}; } catch (\\Error \$error) { echo \$error::class, ': ', \$error->getMessage(); }");

        $this->assertSame($expectedError, $response->getContent());
        $this->assertSame([], $this->getCookies($response));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedCookieProvider(): iterable
    {
        $forbidden = '",", ";", " ", "\t", "\r", "\n", "\013", or "\014"';

        yield 'empty name' => ['setcookie("", "b")', 'ValueError: setcookie(): Argument #1 ($name) ' . (PHP_VERSION_ID < 80400 ? 'cannot' : 'must not') . ' be empty'];

        foreach (['=', ',', ';', ' ', '\t', '\r', '\n', '\013', '\014'] as $character) {
            yield 'name with ' . $character => [
                "setcookie(\"a{$character}\", \"b\")",
                'ValueError: setcookie(): Argument #1 ($name) cannot contain "=", ' . $forbidden,
            ];
        }

        yield 'raw value' => ['setrawcookie("a", "b c")', 'ValueError: setrawcookie(): Argument #2 ($value) cannot contain ' . $forbidden];
        yield 'path' => ['setcookie("a", "b", 0, "/;")', 'ValueError: setcookie(): "path" option cannot contain ' . $forbidden];
        yield 'domain' => ['setrawcookie("a", "b", ["domain" => "a,b"])', 'ValueError: setrawcookie(): "domain" option cannot contain ' . $forbidden];
        yield 'date' => ['setcookie("a", "b", 253402300800)', 'ValueError: setcookie(): "expires" option cannot have a year greater than 9999'];
        yield 'unknown option' => ['setcookie("a", "b", ["Max-Age" => 1])', 'ValueError: setcookie(): option "Max-Age" is invalid'];
        yield 'option without a name' => ['setcookie("a", "b", ["/"])', 'ValueError: setcookie(): option array cannot have numeric keys'];
        yield 'options followed by an argument' => [
            'setcookie("a", "b", [], "/")',
            'ArgumentCountError: setcookie(): Expects exactly 3 arguments when argument #3 ($expires_or_options) is an array',
        ];
        yield 'partitioned' => ['setcookie("a", "b", ["partitioned" => true])', PHP_VERSION_ID < 80500
            ? 'ValueError: setcookie(): option "partitioned" is invalid'
            : 'ValueError: setcookie(): "partitioned" option cannot be used without "secure" option'];
    }

    public function testPartitionedCookie(): void
    {
        if (PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('Added in PHP 8.5');
        }

        $response = $this->runScript('setcookie("a", "b", ["partitioned" => true, "secure" => true, "samesite" => "None"]);');

        $this->assertSame(['a=b; secure; SameSite=None; Partitioned'], $this->getCookies($response));
    }

    public function testUnknownSameSite(): void
    {
        $response = $this->runScript('try { setcookie("a", "b", ["samesite" => "x"]); } catch (ValueError $error) { echo $error->getMessage(); }');

        if (PHP_VERSION_ID < 80600) {
            $this->assertSame(['a=b; SameSite=x'], $this->getCookies($response));
        } else {
            $this->assertSame('setcookie(): "samesite" option must be "Strict", "Lax", "None", or ""', $response->getContent());
            $this->assertSame([], $this->getCookies($response));
        }
    }

    /**
     * PHP calls the error handler of the script even for the errors the script hides.
     */
    #[TestWith(['E_ALL'])]
    #[TestWith(['E_ALL & ~E_DEPRECATED'])]
    #[TestWith(['E_ALL & ~E_USER_DEPRECATED'])]
    public function testAcceptsNullWithADeprecation(string $errorReporting): void
    {
        $response = $this->runScript('error_reporting(' . $errorReporting . ');
            set_error_handler(function ($level, $message) { echo $message, "\n"; });
            setcookie("a", null); setcookie("b", "v", null, "/", null);');

        $this->assertSame([
            'setcookie(): Passing null to parameter #2 ($value) of type string is deprecated',
            'setcookie(): Passing null to parameter #3 ($expires_or_options) of type array|int is deprecated',
            'setcookie(): Passing null to parameter #5 ($domain) of type string is deprecated',
        ], explode("\n", trim($response->getContent())));
        $this->assertSame(['a=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0', 'b=v; path=/'], $this->getCookies($response));
    }

    public function testNullStaysSilentWhenTheScriptHidesDeprecations(): void
    {
        // The deprecation would be displayed, and PHP doesn't start a session once there is some output
        $response = $this->runScript('ini_set("display_errors", "1"); error_reporting(E_ALL & ~E_DEPRECATED);
            setcookie("a", "b", 0, "/", null); session_start(); echo json_encode(session_status() === PHP_SESSION_ACTIVE);');

        $this->assertSame('true', $response->getContent());
        $this->assertSame('a=b; path=/', $this->getCookies($response)[0] ?? null);
    }

    public function testTellsTheScriptWhetherTheCookieIsSent(): void
    {
        $response = $this->runScript('echo json_encode([function_exists("setcookie"), function_exists("setrawcookie"), setcookie("a", "b"), setrawcookie("b", "b"), @setrawcookie("c", "b\0"), headers_list()]);');

        $this->assertSame('[true,true,true,true,false,["Set-Cookie: a=b","Set-Cookie: b=b"]]', $response->getContent());
        $this->assertSame(['a=b', 'b=b'], $this->getCookies($response));
    }

    private function runScript(string $code): Response
    {
        $this->createTestFile('index', '<?php ' . $code);

        return (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/');
    }

    /**
     * @return list<string>
     */
    private function getCookies(Response $response): array
    {
        $cookies = [];

        foreach ($response->getHeaders() as $header) {
            if (str_starts_with($header, 'Set-Cookie: ')) {
                $cookies[] = substr($header, 12);
            }
        }

        return $cookies;
    }
}
