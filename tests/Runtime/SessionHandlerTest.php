<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Runtime;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Runtime\SessionHandler;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

final class SessionHandlerTest extends AbstractHttpCliTestCase
{
    public function testImplementsTheSessionIdInterfaces(): void
    {
        // PHP 8.6 warns when they are missing, PHP 9 will require them
        $handler = new SessionHandler([]);

        $this->assertInstanceOf(SessionIdInterface::class, $handler);
        $this->assertInstanceOf(SessionUpdateTimestampHandlerInterface::class, $handler);
    }

    public function testCreatesValidSessionIds(): void
    {
        $handler = new SessionHandler([]);

        $id = $handler->create_sid();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        $this->assertNotSame($id, $handler->create_sid());
        $this->assertTrue($handler->validateId($id));
        $this->assertTrue($handler->updateTimestamp($id, ''));
    }

    public function testSessionWorksWithDisplayErrorsOn(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('The PHP wrapper is a shell script');
        }

        // Any warning PHP emits while the bootstrap installs the handler would be printed before the script output
        $wrapper = $this->tempDir . '/php';
        file_put_contents($wrapper, sprintf("#!/bin/sh\nexec %s -d display_errors=1 -d error_reporting=-1 \"\$@\"\n", escapeshellarg(PHP_BINARY)));
        chmod($wrapper, 0755);

        $this->createTestFile('index', '<?php session_start(); $_SESSION["count"]++; echo $_SESSION["count"];');

        $response = (new Client($this->testDocumentRoot, phpExecutable: $wrapper))->request(
            'GET',
            'http://localhost/',
            RequestOptions::create()->session([
                'count' => 1,
            ])->build()
        );

        $this->assertSame('2', $response->getContent());
        $this->assertSame([
            'count' => 2,
        ], $response->getSession());
    }

    /**
     * @param array<string, string> $cookies
     * @param list<string> $expectedHeaders
     */
    #[DataProvider('sessionHeadersProvider')]
    public function testSendsTheHeadersOfTheSession(string $code, array $expectedHeaders, array $cookies = []): void
    {
        $this->assertSame($expectedHeaders, $this->requestSession($code, $cookies)[0]);
    }

    /**
     * What php-cgi sends for the same scripts.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2?: array<string, string>}>
     */
    public static function sessionHeadersProvider(): iterable
    {
        $noCache = [
            'Expires: Thu, 19 Nov 1981 08:52:00 GMT',
            'Cache-Control: no-store, no-cache, must-revalidate',
            'Pragma: no-cache',
        ];
        $received = [
            'PHPSESSID' => 'received',
        ];

        yield 'ID chosen by the script' => [
            'session_id("chosen"); session_start();',
            ['Set-Cookie: PHPSESSID=chosen; path=/', ...$noCache],
        ];
        yield 'ID received from the browser' => ['session_start();', $noCache, $received];
        yield 'ID chosen by the script instead of the one received' => [
            'session_id("chosen"); session_start();',
            ['Set-Cookie: PHPSESSID=chosen; path=/', ...$noCache],
            $received,
        ];
        // The handler of PHP that stores sessions in files refuses these characters, others accept them
        yield 'ID with special characters' => [
            'session_id("a;b=c/d~"); session_start();',
            ['Set-Cookie: PHPSESSID=a%3Bb%3Dc%2Fd%7E; path=/', ...$noCache],
        ];
        yield 'name' => [
            'session_name("app"); session_id("chosen"); session_start();',
            ['Set-Cookie: app=chosen; path=/', ...$noCache],
        ];
        yield 'name, with an ID received for another one' => [
            'session_name("app"); session_id("received"); session_start();',
            ['Set-Cookie: app=received; path=/', ...$noCache],
            $received,
        ];
        yield 'cookie parameters' => [
            'session_set_cookie_params(["path" => "/app", "domain" => "example.com", "secure" => true, "httponly" => true, "samesite" => "Lax"]);
            session_id("chosen"); session_start();',
            ['Set-Cookie: PHPSESSID=chosen; path=/app; domain=example.com; secure; HttpOnly; SameSite=Lax', ...$noCache],
        ];
        yield 'options of session_start()' => [
            'session_id("chosen"); session_start(["name" => "app", "cookie_path" => "", "cookie_samesite" => "Strict"]);',
            ['Set-Cookie: app=chosen; SameSite=Strict', ...$noCache],
        ];
        yield 'cookies turned off' => ['session_id("chosen"); session_start(["use_cookies" => "0"]);', $noCache];
        yield 'other cookies' => [
            'header("Set-Cookie: PHPSESSID=old"); header("Set-Cookie: PHPSESSID2=kept", false); header("Set-Cookie: a=1", false);
            session_id("chosen"); session_start(); header("Set-Cookie: b=2", false);',
            ['Set-Cookie: PHPSESSID2=kept', 'Set-Cookie: a=1', 'Set-Cookie: PHPSESSID=chosen; path=/', ...$noCache, 'Set-Cookie: b=2'],
        ];
        yield 'session started again' => [
            'session_start(); session_write_close(); session_start();',
            ['Set-Cookie: PHPSESSID=received; path=/', ...$noCache],
            $received,
        ];
        yield 'session started again after its destruction' => ['session_start(); session_destroy(); session_start();', $noCache, $received];
        yield 'ID chosen once the session is closed' => ['session_start(); session_write_close(); session_id("chosen"); header("X-After: 1");', [...$noCache, 'X-After: 1'], $received];
        yield 'session_reset()' => ['session_start(); header("Cache-Control: private"); session_reset();', [$noCache[0], $noCache[2], 'Cache-Control: private'], $received];

        yield 'cache headers of the script' => [
            'header("Cache-Control: max-age=5"); session_start(); header("Pragma: script");',
            [$noCache[0], $noCache[1], 'Pragma: script'],
            $received,
        ];
        yield 'no cache limiter' => ['session_cache_limiter(""); session_start();', [], $received];
        yield 'unknown cache limiter' => ['session_cache_limiter("unknown"); session_start();', [], $received];
        yield 'private_no_expire' => [
            'touch(__FILE__, 1700000000); session_cache_limiter("private_no_expire"); session_cache_expire(10); session_start();',
            ['Cache-Control: private, max-age=600', 'Last-Modified: Tue, 14 Nov 2023 22:13:20 GMT'],
            $received,
        ];
        yield 'private' => [
            'touch(__FILE__, 1700000000); session_cache_limiter("Private"); session_start();',
            [$noCache[0], 'Cache-Control: private, max-age=10800', 'Last-Modified: Tue, 14 Nov 2023 22:13:20 GMT'],
            $received,
        ];
    }

    public function testPublicCacheLimiterSendsWhenThePageExpires(): void
    {
        [$headers] = $this->requestSession('touch(__FILE__, 1700000000); session_cache_limiter("public"); session_start();', [
            'PHPSESSID' => 'received',
        ]);

        $this->assertStringStartsWith('Expires: ', $headers[0]);
        $this->assertEqualsWithDelta(time() + 10800, strtotime(substr($headers[0], 9)), 30);
        $this->assertSame(['Cache-Control: public, max-age=10800', 'Last-Modified: Tue, 14 Nov 2023 22:13:20 GMT'], array_slice($headers, 1));
    }

    public function testSendsWhenTheSessionCookieExpires(): void
    {
        [$headers] = $this->requestSession('session_id("chosen"); session_start(["cookie_lifetime" => 3600]);');

        $this->assertSame(1, preg_match('/^Set-Cookie: PHPSESSID=chosen; expires=(.+ GMT); Max-Age=3600; path=\/$/', $headers[0], $matches));
        $this->assertEqualsWithDelta(time() + 3600, strtotime($matches[1]), 30);
    }

    public function testNameThatCannotBeInACookie(): void
    {
        // PHP 8.2 accepts it, then starts the session without a cookie. Newer versions keep the previous name.
        [$headers] = $this->requestSession('ob_start(); session_name("my app"); session_start(); ob_end_clean();');

        $this->assertSame([], preg_grep('/^Set-Cookie: my app/', $headers));
    }

    public function testPartitionedSessionCookie(): void
    {
        if (PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('Added in PHP 8.5');
        }

        [$headers] = $this->requestSession('session_id("chosen"); session_start(["cookie_partitioned" => true, "cookie_secure" => true, "cookie_httponly" => true]);');

        $this->assertSame('Set-Cookie: PHPSESSID=chosen; path=/; secure; Partitioned; HttpOnly', $headers[0]);
    }

    #[DataProvider('regeneratedSessionProvider')]
    public function testRegeneratedSessionKeepsItsDataAndSendsItsNewId(string $code, string $expectedData): void
    {
        [$headers, $body, $response] = $this->requestSession('session_start(); ' . $code . ' echo session_id(), json_encode($_SESSION);', [
            'PHPSESSID' => 'received',
        ]);

        $id = substr($body, 0, 32);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        $this->assertSame($expectedData, substr($body, 32));
        $this->assertSame(json_decode($expectedData, true), $response->getSession());
        $this->assertSame(["Set-Cookie: PHPSESSID={$id}; path=/"], array_values((array) preg_grep('/^Set-Cookie/', $headers)));
    }

    /**
     * The client gives {"count": 1} to the session.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function regeneratedSessionProvider(): iterable
    {
        yield 'changed data' => ['$_SESSION["user"] = 5; session_regenerate_id();', '{"count":1,"user":5}'];
        yield 'old session deleted' => ['$_SESSION["user"] = 5; session_regenerate_id(true);', '{"count":1,"user":5}'];
        yield 'several times' => ['$_SESSION["user"] = 5; session_regenerate_id(); $_SESSION["user"]++; session_regenerate_id(true);', '{"count":1,"user":6}'];
        yield 'emptied session' => ['$_SESSION = []; session_regenerate_id(true);', '[]'];
        yield 'strict mode' => ['session_write_close(); session_start(["use_strict_mode" => "1"]); $_SESSION["user"] = 5; session_regenerate_id();', '{"count":1,"user":5}'];
    }

    /**
     * @param array<string, string> $cookies
     * @param list<string> $expectedHeaders
     */
    #[DataProvider('ownHandlerProvider')]
    public function testSendsTheHeadersOfASessionWithTheHandlerOfTheScript(string $code, array $expectedHeaders, array $cookies = []): void
    {
        $handler = <<<'PHP'
            final class OwnHandler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
            {
                public function open(string $path, string $name): bool { return true; }
                public function close(): bool { return true; }
                public function read(string $id): string { return ''; }
                public function write(string $id, string $data): bool { return true; }
                public function destroy(string $id): bool { return true; }
                public function gc(int $max_lifetime): int { return 0; }
                public function create_sid(): string { static $count = 0; return 'new' . ++$count; }
                public function validateId(string $id): bool { return true; }
                public function updateTimestamp(string $id, string $data): bool { return true; }
            }
            session_set_save_handler(new OwnHandler(), false);
            session_cache_limiter('private_no_expire');
            touch(__FILE__, 1700000000);

            PHP;

        $this->assertSame($expectedHeaders, $this->requestSession($handler . $code, $cookies)[0]);
    }

    /**
     * What php-cgi sends for the same scripts.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2?: array<string, string>}>
     */
    public static function ownHandlerProvider(): iterable
    {
        $cache = ['Cache-Control: private, max-age=10800', 'Last-Modified: Tue, 14 Nov 2023 22:13:20 GMT'];
        $received = [
            'PHPSESSID' => 'received',
        ];

        yield 'new session' => [
            'header("X-Before: 1"); session_start(); header("X-After: 1");',
            ['X-Before: 1', 'Set-Cookie: PHPSESSID=new1; path=/', ...$cache, 'X-After: 1'],
        ];
        yield 'session closed before any header' => [
            'session_start(); session_write_close(); header("X-After: 1");',
            ['Set-Cookie: PHPSESSID=new1; path=/', ...$cache, 'X-After: 1'],
        ];
        yield 'headers removed after the start' => ['session_start(); header_remove();', []];
        yield 'headers read after the start' => [
            'session_start(); header("X-Last: " . substr(array_reverse(headers_list())[0], 0, 13));',
            ['Set-Cookie: PHPSESSID=new1; path=/', ...$cache, 'X-Last: Last-Modified'],
        ];
        yield 'ID received from the browser' => ['session_start();', $cache, $received];
        yield 'new ID' => [
            'session_start(); header("Set-Cookie: PHPSESSID=old", false); session_regenerate_id(true);',
            [...$cache, 'Set-Cookie: PHPSESSID=new1; path=/'],
            $received,
        ];
        yield 'new ID, then the session is closed' => [
            'session_start(); header("X-After: 1"); session_regenerate_id(true); session_write_close();',
            [...$cache, 'X-After: 1', 'Set-Cookie: PHPSESSID=new2; path=/'],
        ];
        yield 'destroyed session' => [
            'session_start(); header("X-Before: 1"); session_destroy(); header("X-After: 1");',
            ['Set-Cookie: PHPSESSID=new1; path=/', ...$cache, 'X-Before: 1', 'X-After: 1'],
        ];
        yield 'session never started' => ['session_id("chosen"); header("X-After: 1");', ['X-After: 1']];
        yield 'session started during shutdown' => [
            'session_cache_limiter(""); register_shutdown_function(function () { session_start(); });',
            ['Set-Cookie: PHPSESSID=new1; path=/'],
        ];
    }

    /**
     * @param array<string, string> $cookies
     * @return array{list<string>, string, Response} The headers without the Content-Type, the body and the response
     */
    private function requestSession(string $code, array $cookies = []): array
    {
        $this->createTestFile('index', '<?php ' . $code);

        // The defaults before PHP 8.6
        $php = $this->phpWithIni('-d session.cookie_httponly=0 -d session.cookie_samesite= -d session.use_strict_mode=0 -d session.cookie_lifetime=0');

        $response = (new Client($this->testDocumentRoot, phpExecutable: $php))->request(
            'GET',
            'http://localhost/',
            RequestOptions::create()->cookies($cookies)->session([
                'count' => 1,
            ])->build()
        );

        $headers = array_values(array_filter(
            $response->getHeaders(),
            static fn (string $header): bool => ! str_starts_with($header, 'Content-Type:')
        ));

        return [$headers, $response->getContent(), $response];
    }
}
