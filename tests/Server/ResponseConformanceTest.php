<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\PhpCgiServer;
use n5s\HttpCli\Server\PhpFpmServer;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The response of each script of Conformance/public/scripts, compared with the one that Apache 2.4 and PHP-FPM 8.4 send
 * for it. It was recorded once with the options of RequestConformanceTest, in Conformance/responses.json.
 */
final class ResponseConformanceTest extends AbstractServerTestCase
{
    private const string DIRECTORY = __DIR__ . '/Conformance/';

    /**
     * What a server adds to a response by itself.
     */
    private const array SERVER_HEADERS = ['connection', 'content-length', 'date', 'host', 'keep-alive', 'server', 'transfer-encoding'];

    /**
     * What is received instead of the recorded values, and why, as in RequestConformanceTest.
     */
    private const array BUILT_IN_SERVER_DIFFERENCES = [
        'cgi-status-header' => [[
            'reason' => 'Status is a header of CGI, which Apache turns into the status of the response. PHP sends the others as they are.',
            'values' => [
                'status' => 200,
                'headers' => ['content-type: text/html; charset=UTF-8', 'status: 404 Not Found', 'x-powered-by: PHP/<version>'],
            ],
        ]],
        'exception-display-on' => [[
            'reason' => 'The script is loaded by another one, which is the last call of a trace.',
            'values' => [
                'body' => "\nFatal error: Uncaught RuntimeException: boom in <document root>/scripts/exception-display-on.php:1\nStack trace:\n#0 <router>: require()\n#1 {main}\n  thrown in <document root>/scripts/exception-display-on.php on line 1\n",
            ],
        ]],
        'fatal-display-on' => [[
            'reason' => 'The same as exception-display-on.',
            'values' => [
                'body' => "\nFatal error: Uncaught Error: Call to undefined function undefined_function_xyz() in <document root>/scripts/fatal-display-on.php:1\nStack trace:\n#0 <router>: require()\n#1 {main}\n  thrown in <document root>/scripts/fatal-display-on.php on line 1\n",
            ],
        ]],
        'functions' => [[
            'reason' => 'fastcgi_finish_request() only exists with PHP-FPM. A script has to check it before any use.',
            'values' => [
                'body' => '{"getallheaders":true,"apache_request_headers":true,"fastcgi_finish_request":false,"STDIN":false,"STDOUT":false,"header_is_internal":true,"setcookie_exists":true,"http_response_code":200,"headers_sent":false}',
            ],
        ]],
        'multiple-headers' => [[
            'reason' => 'Apache joins the values of a repeated header, the meaning is the same.',
            'values' => [
                'headers' => ['content-type: text/html; charset=UTF-8', 'x-a: 1', 'x-a: 2', 'x-b: 2', 'x-powered-by: PHP/<version>'],
            ],
        ]],
        'no-content' => [self::CONTENT_TYPE_WITHOUT_BODY],
        'not-modified' => [self::CONTENT_TYPE_WITHOUT_BODY],
        'session-cache-public' => [[
            'reason' => 'The date is the one of the main script, which does not exist for php -S before PHP 8.4. Since then it is another file, see BuiltInServerTest.',
            'before' => 80400,
            'values' => [
                'headers' => [
                    'cache-control: public, max-age=10800',
                    'content-type: text/html; charset=UTF-8',
                    'expires: <date>',
                    'set-cookie: PHPSESSID=<id>; path=/',
                    'x-powered-by: PHP/<version>',
                ],
            ],
        ]],
        'status-line-then-code' => [[
            'reason' => 'PHP 8.5 has a new warning, whatever the server is.',
            'since' => 80500,
            'values' => [
                'body' => "<br />\n<b>Warning</b>:  http_response_code(): Calling http_response_code() after header('HTTP/...') has no effect in <b><document root>/scripts/status-line-then-code.php</b> on line <b>1</b><br />\n503",
            ],
        ]],
    ];

    private const array CONTENT_TYPE_WITHOUT_BODY = [
        'reason' => 'Apache removes the type of a response that has no body, PHP always sends it.',
        'values' => [
            'headers' => ['content-type: text/html; charset=UTF-8', 'x-powered-by: PHP/<version>'],
        ],
    ];

    /**
     * The same for php-cgi.
     */
    private const array PHP_CGI_DIFFERENCES = [
        'early-flush-then-status' => [[
            'reason' => 'flush() does not send the headers with php-cgi before PHP 8.4.',
            'before' => 80400,
            'values' => [
                'status' => 500,
                'body' => 'a500',
            ],
        ]],
        'headers-sent-after-flush' => [[
            'reason' => 'The same as early-flush-then-status.',
            'before' => 80400,
            'values' => [
                'body' => "outbool(false)\n",
            ],
        ]],
        'functions' => self::BUILT_IN_SERVER_DIFFERENCES['functions'],
        'multiple-headers' => self::BUILT_IN_SERVER_DIFFERENCES['multiple-headers'],
        'no-content' => self::BUILT_IN_SERVER_DIFFERENCES['no-content'],
        'status-line-then-code' => self::BUILT_IN_SERVER_DIFFERENCES['status-line-then-code'],
    ];

    /**
     * The same for PHP-FPM, that Apache used too.
     */
    private const array PHP_FPM_DIFFERENCES = [
        'early-flush-then-status' => self::PHP_CGI_DIFFERENCES['early-flush-then-status'],
        'headers-sent-after-flush' => self::PHP_CGI_DIFFERENCES['headers-sent-after-flush'],
        'multiple-headers' => self::PHP_CGI_DIFFERENCES['multiple-headers'],
        'no-content' => self::PHP_CGI_DIFFERENCES['no-content'],
        'status-line-then-code' => self::PHP_CGI_DIFFERENCES['status-line-then-code'],
    ];

    private const array ACCEPTED_DIFFERENCES = [
        BuiltInServer::class => self::BUILT_IN_SERVER_DIFFERENCES,
        PhpCgiServer::class => self::PHP_CGI_DIFFERENCES,
        PhpFpmServer::class => self::PHP_FPM_DIFFERENCES,
    ];

    /**
     * @param class-string<BuiltInServer|PhpCgiServer|PhpFpmServer> $server
     */
    #[DataProvider('provideNames')]
    public function testTheResponseIsTheOneOfAWebServer(string $server, string $name): void
    {
        $this->assertTheResponseIsTheOneOfAWebServer(self::createServerOf($server, RequestConformanceTest::PHP_OPTIONS), $name);
    }

    /**
     * All of them in the same process, twice: a script must not change the response of another one.
     */
    public function testTheResponsesAreTheSameWithAKeptProcess(): void
    {
        $server = self::createServerOf(PhpCgiServer::class, RequestConformanceTest::PHP_OPTIONS, maxRequests: 0);

        foreach ([...self::getScripts(), ...array_reverse(self::getScripts())] as $name) {
            $this->assertTheResponseIsTheOneOfAWebServer($server, $name);
        }
    }

    public function testEveryScriptHasARecordedResult(): void
    {
        $this->assertSame(self::getScripts(), array_keys(self::getRecordedResults()));
        $this->assertSame([], array_diff(array_keys(self::BUILT_IN_SERVER_DIFFERENCES + self::PHP_CGI_DIFFERENCES), self::getScripts()));
    }

    /**
     * @return iterable<string, array{class-string<BuiltInServer|PhpCgiServer|PhpFpmServer>, string}>
     */
    public static function provideNames(): iterable
    {
        foreach (self::getScripts() as $name) {
            yield $name . ' with php -S' => [BuiltInServer::class, $name];
            yield $name . ' with php-cgi' => [PhpCgiServer::class, $name];
            yield $name . ' with php-fpm' => [PhpFpmServer::class, $name];
        }
    }

    /**
     * @return list<string>
     */
    public static function getScripts(): array
    {
        $names = array_map(
            static fn (string $file): string => basename($file, '.php'),
            glob(self::DIRECTORY . 'public/scripts/*.php') ?: [],
        );
        sort($names);

        return $names;
    }

    public static function createRequest(string $name): Request
    {
        $url = 'http://localhost/scripts/' . $name . '.php';

        return match ($name) {
            'head-with-output' => new Request('HEAD', $url),
            'input-twice-stream' => new Request('POST', $url, [['Content-Type', 'text/plain']], 'abcdefgh'),
            'zlib-output-compression' => new Request('GET', $url, [['Accept-Encoding', 'gzip']]),
            default => new Request('GET', $url),
        };
    }

    /**
     * Replaces what changes at each request or on each machine.
     *
     * @param list<string> $lines
     * @return array{status: int, headers: list<string>, body: string}
     */
    public static function normalize(int $statusCode, array $lines, string $content, string $documentRoot): array
    {
        $headers = [];

        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower($name);

            if (! in_array($name, self::SERVER_HEADERS, true)) {
                $headers[] = [$name, trim($value)];
            }
        }

        usort($headers, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $replaceVariables = static fn (string $text): string => (string) preg_replace(
            [
                '~(' . preg_quote($documentRoot, '~') . '|' . preg_quote((string) realpath($documentRoot), '~') . ')[/\\\\]scripts[/\\\\]~',
                '~PHP(\\\\?/)8\.\d+\.\d+[\w.+-]*~',
                '~(PHPSESSID|MYSESS)=[\w,-]{20,}~',
                '~\w{3}, \d\d[ -]\w{3}[ -]\d{4} \d\d:\d\d:\d\d GMT~',
                '~#0 .+router\.php\(\d+\)~',
            ],
            ['<document root>/scripts/', 'PHP$1<version>', '$1=<id>', '<date>', '#0 <router>'],
            $text,
        );

        // The compressed bytes name the system that made them
        if (str_starts_with($content, "\x1f\x8b")) {
            $content = 'gzip: ' . gzdecode($content);
        }

        if (strlen($content) > 1000 || preg_match('//u', $content) !== 1) {
            $content = sprintf('%d bytes, md5 %s', strlen($content), md5($content));
        }

        return [
            'status' => $statusCode,
            'headers' => array_map(static fn (array $header): string => $replaceVariables(implode(': ', $header)), $headers),
            'body' => $replaceVariables($content),
        ];
    }

    protected function getDocumentRoot(): string
    {
        return self::DIRECTORY . 'public';
    }

    private function assertTheResponseIsTheOneOfAWebServer(ServerInterface $server, string $name): void
    {
        $connection = $this->send($server, self::createRequest($name));
        $response = self::normalize($connection->getStatusCode(), $connection->getHeaders(), $connection->getContent(), $this->getDocumentRoot());

        $this->assertSame(self::applyDifferences(self::getRecordedResults()[$name], self::ACCEPTED_DIFFERENCES[$server::class], $name), $response, $name);
    }

    /**
     * @return array<string, array{status: int, headers: list<string>, body: string}>
     */
    private static function getRecordedResults(): array
    {
        return json_decode((string) file_get_contents(self::DIRECTORY . 'responses.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
