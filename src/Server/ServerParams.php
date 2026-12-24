<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\Url;

/**
 * The $_SERVER entries that a web server takes from its configuration and from the script it found. REQUEST_URI and
 * QUERY_STRING are not here: the server that receives the request gives them.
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
}
