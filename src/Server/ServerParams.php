<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\Url;

/**
 * The $_SERVER entries that a web server gives to PHP.
 *
 * @internal
 */
final class ServerParams
{
    private const array DEFAULT_PORTS = [
        'http' => 80,
        'https' => 443,
    ];

    /**
     * With the last one, php-cgi runs the file of PATH_TRANSLATED instead of the script. The others are settings for
     * php-fpm.
     */
    private const array REFUSED_BY_CGI = ['PHP_VALUE', 'PHP_ADMIN_VALUE', 'REDIRECT_URL'];

    /**
     * Headers that are not given to the script. The first ones describe how a client sends the body, which is decided by
     * the connection. The last one would be HTTP_PROXY, the configuration of many HTTP clients.
     */
    private const array DROPPED_BY_CGI = ['HTTP_CONTENT_LENGTH', 'HTTP_TRANSFER_ENCODING', 'HTTP_EXPECT', 'HTTP_PROXY'];

    /**
     * What comes from the configuration of a server and from the script it found, without what it reads in the request:
     * REQUEST_URI, QUERY_STRING and the headers.
     *
     * The server name and port come from the URL, even when the request has another Host header.
     *
     * @param string $documentRoot Without a separator at the end, unless it is the root of a filesystem
     * @param array<string, string|null> $clientParams
     * @param array<string, string|null> $requestParams Win over the ones of the client, which win over the computed ones
     * @return array<string, string|null> Entries of $_SERVER, null for one that must not exist
     */
    public static function fromRequest(
        Request $request,
        Script $script,
        string $documentRoot,
        array $clientParams = [],
        array $requestParams = [],
    ): array {
        $url = Url::parse($request->url);
        $hasPathInfo = $script->pathInfo !== '';
        $directory = rtrim($documentRoot, '/\\');

        return array_replace([
            'REQUEST_METHOD' => $request->method,
            'REQUEST_SCHEME' => $url->scheme,
            'HTTPS' => $url->scheme === 'https' ? 'on' : null,
            // Apache removes the dot of a fully qualified name too
            'SERVER_NAME' => rtrim($url->host, '.'),
            'SERVER_PORT' => (string) ($url->port ?? self::DEFAULT_PORTS[$url->scheme]),
            'DOCUMENT_ROOT' => $documentRoot,
            'SCRIPT_NAME' => $script->scriptName,
            'SCRIPT_FILENAME' => $directory . $script->scriptName,
            'PATH_INFO' => $hasPathInfo ? $script->pathInfo : null,
            'PATH_TRANSLATED' => $hasPathInfo ? $directory . $script->pathInfo : null,
            'PHP_SELF' => $script->scriptName . $script->pathInfo,
            // The built-in server adds them to CONTENT_TYPE and CONTENT_LENGTH, no other one does
            'HTTP_CONTENT_TYPE' => null,
            'HTTP_CONTENT_LENGTH' => null,
        ], $clientParams, $requestParams);
    }

    /**
     * What php-cgi has to be told: it doesn't read the request, unlike the built-in server.
     *
     * @param array<string, string|null> $serverParams The ones of fromRequest()
     * @return array<string, string>
     * @throws InvalidArgumentException When PHP would run another file, or with other settings
     */
    public static function toCgi(Request $request, Script $script, string $documentRoot, array $serverParams): array
    {
        $scriptFilename = rtrim($documentRoot, '/\\') . $script->scriptName;

        // PHP opens it, and no other file than the one that was checked can run
        if (array_key_exists('SCRIPT_FILENAME', $serverParams) && ! in_array($serverParams['SCRIPT_FILENAME'], [$scriptFilename, $script->realPath], true)) {
            throw new InvalidArgumentException('SCRIPT_FILENAME can not be changed: it is the file that PHP runs.');
        }

        foreach (self::REFUSED_BY_CGI as $name) {
            if (isset($serverParams[$name])) {
                throw new InvalidArgumentException(sprintf('%s can not be given: it would change what PHP runs, or how.', $name));
            }
        }

        $target = $request->getRequestTarget();
        $params = [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_SOFTWARE' => 'n5s/http-cli',
            'SERVER_ADDR' => '127.0.0.1',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '0',
            'REQUEST_URI' => $target,
            'QUERY_STRING' => explode('?', $target, 2)[1] ?? '',
            'SCRIPT_FILENAME' => $scriptFilename,
            'HTTP_HOST' => Url::parse($request->url)->getHostHeader(),
        ];
        $headers = [];

        foreach ($request->headers as [$name, $value]) {
            // As Apache and nginx do: X_Forwarded_For would pass for X-Forwarded-For
            if (preg_match('/^[0-9A-Za-z-]+$/D', $name) === 1) {
                $headers['HTTP_' . strtoupper(strtr($name, '-', '_'))][] = $value;
            }
        }

        $params = array_replace($params, array_map(static fn (array $values): string => implode(', ', $values), $headers));

        if (isset($params['HTTP_CONTENT_TYPE'])) {
            $params['CONTENT_TYPE'] = $params['HTTP_CONTENT_TYPE'];
            unset($params['HTTP_CONTENT_TYPE']);
        }

        $params = array_diff_key(array_replace($params, $serverParams), array_flip(self::DROPPED_BY_CGI));

        foreach ($params as $name => $value) {
            // The type of the array is not checked when it is given
            if ($value !== null && ! is_string($value)) {
                throw new InvalidArgumentException(sprintf('The server parameter "%s" must be a string or null, %s given.', $name, get_debug_type($value)));
            }
        }

        return array_filter($params, static fn (?string $value): bool => $value !== null);
    }
}
