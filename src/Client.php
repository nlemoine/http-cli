<?php

declare(strict_types=1);

namespace n5s\HttpCli;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\ScriptResolver;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\ScriptNotFoundException;
use n5s\HttpCli\Exception\ScriptNotReadableException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\RequestFactory;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\PendingResponse;
use n5s\HttpCli\Server\ServerInterface;
use n5s\HttpCli\Server\ServerParams;
use RuntimeException;

final readonly class Client
{
    private string $documentRoot;

    /**
     * @param string|null $frontController A path relative to the document root, or an absolute one inside it. Null when there
     *                                     is none.
     * @param array<string, string|null> $serverParams Entries of $_SERVER for every request, which win over the ones made
     *                                                 from it. Null removes one.
     * @param ServerInterface $server Runs the scripts. Several clients can use the same one, which then keeps the sessions
     *                                of all of them. So does a clone of a client.
     * @param int $maxHostConnections Requests that can have a PHP at the same time, those of the other clients of the server
     *                                included. The others wait for their turn, which doesn't count in their timeout.
     */
    public function __construct(
        string $documentRoot,
        private ?string $frontController = 'index.php',
        private ?StaticFiles $staticFiles = null,
        private array $serverParams = [],
        private ServerInterface $server = new BuiltInServer(),
        private int $maxHostConnections = 6,
    ) {
        if ($documentRoot === '') {
            throw new InvalidArgumentException('The document root must not be empty.');
        }

        if ($maxHostConnections < 1) {
            throw new InvalidArgumentException('The maximum number of connections must be at least 1.');
        }

        foreach ($serverParams as $name => $value) {
            // The types of an array are not checked when it is given
            if ($value !== null && ! is_string($value)) {
                throw new InvalidArgumentException(sprintf('The server parameter "%s" must be a string or null, %s given.', $name, get_debug_type($value)));
            }
        }

        if (preg_match('#^(?:[/\\\\]|[A-Za-z]:)#', $documentRoot) !== 1) {
            // Relative to the directory of the caller, while the script runs in its own one. A directory that doesn't
            // exist is reported by the request.
            $documentRoot = realpath($documentRoot) ?: (getcwd() ?: '.') . DIRECTORY_SEPARATOR . $documentRoot;
        } elseif (preg_match('#[/\\\\]\.\.?(?:[/\\\\]|$)#D', $documentRoot) === 1) {
            // As in __DIR__ . '/../public': PHP refuses to run a script with such a path over FastCGI
            $documentRoot = realpath($documentRoot) ?: $documentRoot;
        }

        $documentRoot = rtrim($documentRoot, '/\\');

        // The root of a filesystem keeps its separator: without it, PHP would take it for the current directory
        $this->documentRoot = preg_match('#^(?:[A-Za-z]:)?$#D', $documentRoot) === 1 ? $documentRoot . DIRECTORY_SEPARATOR : $documentRoot;
    }

    /**
     * Send the request that the options describe, and wait for the whole response.
     *
     * Unlike send(), it gives a session to the script when the options have none: an empty one, unless the server can't.
     *
     * @throws InvalidArgumentException When an option can't be sent, or when PHP would refuse the request
     * @throws TransportException When PHP can't be started, takes too long or gives no valid response
     * @throws RuntimeException When the document root doesn't exist
     */
    public function request(string $method, string $url, ?RequestOptions $options = null): Response
    {
        $options ??= new RequestOptions();

        try {
            $defaultSession = $this->server->supportsSession() ? [] : null;
        } catch (ConnectException) {
            // No server is available. A static file needs none, and a script gets the same exception below.
            $defaultSession = null;
        }

        return $this->send(RequestFactory::fromOptions($method, $url, $options), new TransferOptions(
            timeout: $options->timeout ?? TransferOptions::DEFAULT_TIMEOUT,
            session: $options->session ?? $defaultSession,
        ));
    }

    /**
     * Send a request to the script it names, or to the front controller, and wait for the whole response.
     *
     * A missing script gives a 404, and one that can't be read a 403: PHP is not started for them, nor for a static file.
     *
     * @throws InvalidArgumentException When PHP would refuse the request
     * @throws TransportException When PHP can't be started, takes too long or gives no valid response
     * @throws RuntimeException When the document root doesn't exist
     */
    public function send(Request $request, TransferOptions $options = new TransferOptions()): Response
    {
        return $this->start($request, $options)->getResponse();
    }

    /**
     * Start a request without waiting for its response. The ones that a client has started progress together, each time
     * one of them is waited for.
     *
     * When PHP is not needed, the response is already there, and the callbacks have been called when this method returns.
     *
     * @internal
     *
     * @throws InvalidArgumentException When PHP would refuse the request, or when the server can't give a session
     * @throws TransportException When PHP can't be started. Some systems only tell it later, with the response.
     * @throws RuntimeException When the document root doesn't exist
     */
    public function start(Request $request, TransferOptions $options = new TransferOptions()): PendingResponse
    {
        // Whatever the URL gives: a missing script has no session to change, but its response would have one
        if ($options->session !== null && ! $this->server->supportsSession()) {
            throw new InvalidArgumentException('The server can not give a session to the script, PHP-FPM keeps its own ones: send the cookie of the session, or use another server.');
        }

        $path = Url::parse($request->url)->path;
        $resolver = new ScriptResolver($this->documentRoot, $this->frontController);

        try {
            $script = $resolver->resolvePath($path);

            if ($script === null) {
                $response = $this->serveStaticFile($resolver->resolveDocumentRoot(), $request->method, $path, $options->session);

                if ($response !== null) {
                    return PendingResponse::fromResponse($response, $options);
                }

                $script = $resolver->resolveFrontController();
            }
        } catch (ScriptNotFoundException|ScriptNotReadableException $e) {
            // Not with the message of the exception, which holds the path of the request
            [$statusCode, $reasonPhrase, $content] = $e instanceof ScriptNotFoundException
                ? [404, 'Not Found', "File not found.\n"]
                : [403, 'Forbidden', "Access denied.\n"];

            return PendingResponse::fromResponse(new Response(
                statusCode: $statusCode,
                headers: ['Content-Type: text/plain; charset=UTF-8'],
                content: $request->method === 'HEAD' ? '' : $content,
                session: $options->session,
                reasonPhrase: $reasonPhrase,
            ), $options);
        }

        $serverParams = ServerParams::fromRequest($request, $script, $this->documentRoot, $this->serverParams);

        return PendingResponse::fromConnection($this->server->start($request, $script, $this->documentRoot, $serverParams, $options, $this->maxHostConnections), $this->server);
    }

    /**
     * Answer a request for a static file of the document root, without starting PHP.
     *
     * @param string $path Path of the request URL
     * @param array<string, mixed>|null $session The one of the response: no script changes it
     * @return Response|null Null when static files are not enabled, or when this request isn't one for a file they
     *                       serve: the front controller then gets it
     */
    private function serveStaticFile(string $documentRootRealPath, string $method, string $path, ?array $session): ?Response
    {
        if ($this->staticFiles === null || ! in_array($method, ['GET', 'HEAD'], true)) {
            return null;
        }

        $file = $this->staticFiles->resolve($documentRootRealPath, $path, $this->frontController !== null);

        if ($file === null) {
            return null;
        }

        [$realPath, $contentType] = $file;

        if ($method === 'HEAD') {
            // A HEAD response has the headers of the GET one and no body: the file doesn't have to be read
            $content = '';
            $contentLength = is_readable($realPath) ? @filesize($realPath) : false;
        } else {
            // Silenced: the file may have been removed or made unreadable since it was resolved
            $content = @file_get_contents($realPath);
            $contentLength = $content === false ? false : strlen($content);
        }

        if ($content === false || $contentLength === false) {
            return null;
        }

        $headers = [
            'Content-Type: ' . $contentType,
            'Content-Length: ' . $contentLength,
        ];

        $modificationTime = @filemtime($realPath);

        if ($modificationTime !== false) {
            $headers[] = 'Last-Modified: ' . gmdate('D, d M Y H:i:s', $modificationTime) . ' GMT';
        }

        return new Response(
            statusCode: 200,
            headers: $headers,
            content: $content,
            session: $session,
            reasonPhrase: 'OK',
        );
    }
}
