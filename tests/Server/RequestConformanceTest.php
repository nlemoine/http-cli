<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use InvalidArgumentException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\PhpCgiServer;
use n5s\HttpCli\Server\PhpFpmServer;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a script sees of a request, compared with what it sees of the same bytes behind Apache 2.4 and PHP-FPM 8.4. It
 * was recorded once with the options below, in Conformance/requests.json.
 */
final class RequestConformanceTest extends AbstractServerTestCase
{
    /**
     * The values of the php.ini that PHP comes with, whatever the ones of the machine and of the version.
     */
    public const array PHP_OPTIONS = [
        '-n',
        '-d', 'display_errors=1',
        '-d', 'display_startup_errors=1',
        '-d', 'html_errors=1',
        '-d', 'log_errors=0',
        '-d', 'error_reporting=-1',
        '-d', 'output_buffering=4096',
        '-d', 'max_execution_time=30',
        '-d', 'memory_limit=128M',
        '-d', 'post_max_size=8M',
        '-d', 'upload_max_filesize=2M',
        '-d', 'variables_order=GPCS',
        '-d', 'request_order=GP',
        '-d', 'register_argc_argv=0',
        '-d', 'session.use_strict_mode=0',
        '-d', 'session.cookie_httponly=0',
        '-d', 'session.cookie_samesite=',
    ];

    private const string DIRECTORY = __DIR__ . '/Conformance/';

    /**
     * What the script sees instead of the recorded values, null for nothing, and why. All the other values must be the
     * same. An asterisk is for every request, `before` and `since` limit a difference to some versions of PHP.
     */
    private const array BUILT_IN_SERVER_DIFFERENCES = [
        '*' => [[
            'reason' => 'It is the version of CGI. php -S does not use CGI, so it does not set it.',
            'values' => [
                'server/GATEWAY_INTERFACE' => null,
            ],
        ]],
        'path-info' => [[
            'reason' => 'Apache gives the translated path of its FallbackResource. It is the path info under the document root, as RFC 3875 says.',
            'values' => [
                'server/PATH_TRANSLATED' => '/document-root/extra/path',
            ],
        ]],
        'path-info-of-the-front-controller' => [[
            'reason' => 'The same as path-info.',
            'values' => [
                'server/PATH_TRANSLATED' => '/document-root/foo/bar',
            ],
        ]],
        'form-over-post-max-size' => [self::REFUSED_BY_PHP],
        'large-binary-put' => [self::REFUSED_BY_PHP],
        'large-binary-post' => [self::REFUSED_BY_PHP],
        'multipart-over-max-file-uploads' => [[
            'reason' => 'php -S before PHP 8.4 reads the form after the startup of the request.',
            'before' => 80400,
            'values' => [
                'warnings' => 'Warning:  Maximum number of allowable file uploads has been exceeded',
            ],
        ]],
        'multipart-without-boundary' => [[
            'reason' => 'The same as multipart-over-max-file-uploads.',
            'before' => 80400,
            'values' => [
                'warnings' => 'Warning:  Missing boundary in multipart/form-data POST data',
            ],
        ]],
        'form-lowercase-header' => [[
            'reason' => self::HEADER_CASE,
            'values' => [
                'headers/Content-Type' => null,
                'headers/content-type' => 'application/x-www-form-urlencoded',
            ],
        ]],
        'cookie-lowercase-header' => [[
            'reason' => self::HEADER_CASE,
            'values' => [
                'headers/Cookie' => null,
                'headers/cookie' => 'a=1',
            ],
        ]],
        'authorization-lowercase-header' => [[
            'reason' => self::HEADER_CASE,
            'values' => [
                'headers/Authorization' => null,
                'headers/authorization' => 'Basic dXNlcjpwYXNz',
            ],
        ]],
        'header-case' => [[
            'reason' => self::HEADER_CASE,
            'values' => [
                'headers/Accept-Language' => null,
                'headers/Content-Type' => null,
                'headers/User-Agent' => null,
                'headers/USER-AGENT' => 'ua/1',
                'headers/aCcEpT-LaNgUaGe' => 'fr',
                'headers/content-type' => 'application/json',
            ],
        ]],
        'header-content-md5' => [[
            'reason' => self::HEADER_CASE,
            'values' => [
                'headers/Content-Md5' => null,
                'headers/Content-MD5' => 'Q2hlY2sgSW50ZWdyaXR5IQ==',
            ],
        ]],
        'header-odd-names' => [[
            'reason' => 'Apache drops the names with an underscore or a dot, php -S does not.',
            'values' => [
                'server/HTTP_X_DOT' => '2',
                'server/HTTP_X_UNDER_MIX' => '5',
                'server/HTTP_X_UNDER_SCORE' => '1',
                'headers/X-Under_Mix' => '5',
                'headers/X.Dot' => '2',
                'headers/X_Under_Score' => '1',
            ],
        ]],
        'header-other-host' => [[
            'reason' => 'The server name is the one of the URL. Apache takes it from the Host header by default, nginx does not.',
            'values' => [
                'server/SERVER_NAME' => 'localhost',
            ],
        ]],
        'header-other-host-and-port' => [[
            'reason' => 'The same as header-other-host.',
            'values' => [
                'server/SERVER_NAME' => 'localhost',
                'server/SERVER_PORT' => '80',
            ],
        ]],
        'header-proxy' => [[
            'reason' => 'php -S gives this header to getallheaders(). It is not in $_SERVER, which is the part that matters.',
            'values' => [
                'headers/Proxy' => 'http://proxy.example:3128',
            ],
        ]],
        'header-sixty-four-kilobytes' => [[
            'reason' => 'Too large for the FastCGI module of Apache, which leaves it out. php -S takes up to 80 KB of headers.',
            'values' => [
                'server/HTTP_X_HUGE' => '65536 bytes, md5 e4294dc43fdb86aa8b9f2d9d10b52d43',
                'headers/X-Huge' => '65536 bytes, md5 e4294dc43fdb86aa8b9f2d9d10b52d43',
            ],
        ]],
        'method-trace' => [[
            'reason' => 'Apache answers this method itself, the script does not run.',
            'values' => [
                'get' => [
                    'a' => '1',
                ],
                'post' => [],
                'cookie' => [],
                'files' => [],
                'request' => [
                    'a' => '1',
                ],
                'server' => [
                    'DOCUMENT_ROOT' => '/document-root',
                    'HTTP_HOST' => 'localhost',
                    'PHP_SELF' => '/probe.php',
                    'QUERY_STRING' => 'a=1',
                    'REQUEST_METHOD' => 'TRACE',
                    'REQUEST_SCHEME' => 'http',
                    'REQUEST_URI' => '/probe.php?a=1',
                    'SCRIPT_FILENAME' => '/document-root/probe.php',
                    'SCRIPT_NAME' => '/probe.php',
                    'SERVER_NAME' => 'localhost',
                    'SERVER_PORT' => '80',
                    'SERVER_PROTOCOL' => 'HTTP/1.1',
                ],
                'input' => '',
                'second_input' => true,
                'headers' => [
                    'Host' => 'localhost',
                ],
                'filter_input' => '1',
            ],
        ]],
    ];

    private const string HEADER_CASE = 'getallheaders() of php -S gives the names as they were sent, the FastCGI one builds them from $_SERVER. Names of headers have no case.';

    private const array REFUSED_BY_PHP = [
        'reason' => 'Since PHP 8.6, php -S refuses a body over post_max_size itself, whatever the method. The script does not run, it does with CGI.',
        'since' => 80600,
        'values' => [
            'status' => 413,
        ] + self::NOTHING,
    ];

    private const array NOTHING = [
        'status' => null,
        'warnings' => null,
        'get' => null,
        'post' => null,
        'cookie' => null,
        'files' => null,
        'request' => null,
        'server' => null,
        'input' => null,
        'second_input' => null,
        'headers' => null,
        'filter_input' => null,
    ];

    /**
     * The same for php-cgi.
     */
    private const array PHP_CGI_DIFFERENCES = [
        'path-info' => self::BUILT_IN_SERVER_DIFFERENCES['path-info'],
        'path-info-of-the-front-controller' => self::BUILT_IN_SERVER_DIFFERENCES['path-info-of-the-front-controller'],
        'header-other-host' => self::BUILT_IN_SERVER_DIFFERENCES['header-other-host'],
        'header-other-host-and-port' => self::BUILT_IN_SERVER_DIFFERENCES['header-other-host-and-port'],
        'multipart-over-max-file-uploads' => self::BUILT_IN_SERVER_DIFFERENCES['multipart-over-max-file-uploads'],
        'multipart-without-boundary' => self::BUILT_IN_SERVER_DIFFERENCES['multipart-without-boundary'],
        'header-sixty-four-kilobytes' => [[
            'reason' => 'Too large for the FastCGI module of Apache, which leaves it out. The client refuses it: php-cgi reads a variable in one record only.',
            'values' => [
                'exception' => '"HTTP_X_HUGE" is too long for FastCGI: 65535 bytes with its name at most.',
            ] + self::NOTHING,
        ]],
        'method-trace' => [...self::BUILT_IN_SERVER_DIFFERENCES['method-trace'], [
            'reason' => 'The same as every other script behind a web server.',
            'values' => [
                'server/GATEWAY_INTERFACE' => 'CGI/1.1',
            ],
        ]],
    ];

    /**
     * The same for PHP-FPM, that Apache used too.
     */
    private const array PHP_FPM_DIFFERENCES = [
        'path-info' => [self::NO_PATH_TRANSLATED],
        'path-info-of-the-front-controller' => [self::NO_PATH_TRANSLATED],
    ] + self::PHP_CGI_DIFFERENCES;

    private const array NO_PATH_TRANSLATED = [
        'reason' => 'nginx does not give it by default. With cgi.fix_pathinfo=0, PHP-FPM runs the file it names instead of the script.',
        'values' => [
            'server/PATH_TRANSLATED' => null,
        ],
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
    public function testTheScriptSeesTheRequestAsBehindAWebServer(string $server, string $name): void
    {
        $this->assertTheScriptSeesTheRequestAsBehindAWebServer(self::createServerOf($server, self::PHP_OPTIONS), $name);
    }

    /**
     * All of them in the same process, twice: a request must leave nothing to another one.
     */
    public function testTheRequestsAreTheSameWithAKeptProcess(): void
    {
        $server = self::createServerOf(PhpCgiServer::class, self::PHP_OPTIONS, maxRequests: 0);
        $names = array_keys(self::getRequests());

        foreach ([...$names, ...array_reverse($names)] as $name) {
            $this->assertTheScriptSeesTheRequestAsBehindAWebServer($server, $name);
        }
    }

    public function testEveryRequestHasARecordedResult(): void
    {
        $names = array_keys(self::getRequests());

        $this->assertSame($names, array_keys(self::getRecordedResults()));
        $this->assertSame([], array_diff(array_keys(self::BUILT_IN_SERVER_DIFFERENCES + self::PHP_FPM_DIFFERENCES), ['*', ...$names]));
    }

    /**
     * @return iterable<string, array{class-string<BuiltInServer|PhpCgiServer|PhpFpmServer>, string}>
     */
    public static function provideNames(): iterable
    {
        foreach (array_keys(self::getRequests()) as $name) {
            yield $name . ' with php -S' => [BuiltInServer::class, $name];
            yield $name . ' with php-cgi' => [PhpCgiServer::class, $name];
            yield $name . ' with php-fpm' => [PhpFpmServer::class, $name];
        }
    }

    /**
     * @return array<string, mixed> The status, the values that the script saw, by path, and the warnings before them
     */
    public static function normalize(int $statusCode, string $content): array
    {
        $values = [
            'status' => $statusCode,
        ];
        $position = strpos($content, '{"get":');

        if ($position === false) {
            return $values;
        }

        $warnings = trim(html_entity_decode(strip_tags(substr($content, 0, $position))));

        if ($warnings !== '') {
            $values['warnings'] = (string) preg_replace('/ in \S+ on line \d+/', '', $warnings);
        }

        return $values + json_decode(substr($content, $position), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, callable(): Request>
     */
    public static function getRequests(): array
    {
        return require self::DIRECTORY . 'requests.php';
    }

    protected function getDocumentRoot(): string
    {
        return self::DIRECTORY . 'public';
    }

    private function assertTheScriptSeesTheRequestAsBehindAWebServer(ServerInterface $server, string $name): void
    {
        try {
            $connection = $this->send($server, self::getRequests()[$name]());
            $seen = self::normalize($connection->getStatusCode(), $connection->getContent());
        } catch (InvalidArgumentException $e) {
            $seen = [
                'exception' => $e->getMessage(),
            ];
        }

        $this->assertSame(self::applyDifferences(self::getRecordedResults()[$name], self::ACCEPTED_DIFFERENCES[$server::class], $name), $seen, $name);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function getRecordedResults(): array
    {
        return json_decode((string) file_get_contents(self::DIRECTORY . 'requests.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
