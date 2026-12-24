<?php

declare(strict_types=1);

namespace n5s\HttpCli;

use Exception;
use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\PathSegments;
use n5s\HttpCli\DocumentRoot\ScriptResolver;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Exception\ScriptNotFoundException;
use n5s\HttpCli\Exception\ScriptNotReadableException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;
use n5s\HttpCli\Response\PendingResponse;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Runtime\RequestSuperglobal;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\ServerInterface;
use n5s\HttpCli\Server\ServerParams;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

final class Client
{
    private const array PHP_DISABLED_FUNCTIONS = [
        'header',
        'header_remove',
        'headers_list',
        'headers_sent',
        'http_response_code',
        'setcookie',
        'setrawcookie',
        'php_sapi_name',
        'is_uploaded_file',
        'move_uploaded_file',
    ];

    private readonly string $documentRoot;

    /**
     * Holds no process between two requests, but the files of the sessions that PHP keeps
     */
    private ?ServerInterface $server = null;

    /**
     * request() doesn't use the last four parameters.
     *
     * @param array<string, string|null> $serverParams Entries of $_SERVER for every request, which win over the ones made
     *                                                 from it. Null removes one.
     * @param array<string, string|false> $env Environment variables of PHP, on top of the ones of the current process.
     *                                         False removes one.
     * @param list<string> $phpOptions Arguments for the PHP binary, such as ['-d', 'memory_limit=256M']
     * @param int $maxHostConnections Requests that can have a PHP at the same time. The others wait for their turn, which
     *                                doesn't count in their timeout.
     */
    public function __construct(
        string $documentRoot,
        private readonly ?string $file = 'index.php',
        private readonly ?GlobalsHandler $globalsHandler = null,
        private ?string $phpExecutable = null,
        private readonly ?StaticFiles $staticFiles = null,
        private readonly array $serverParams = [],
        private readonly array $env = [],
        private readonly array $phpOptions = [],
        private readonly int $maxHostConnections = 6,
    ) {
        if ($documentRoot === '') {
            throw new InvalidArgumentException('The document root must not be empty.');
        }

        if ($maxHostConnections < 1) {
            throw new InvalidArgumentException('The maximum number of connections must be at least 1.');
        }

        if (preg_match('#^(?:[/\\\\]|[A-Za-z]:)#', $documentRoot) !== 1) {
            // Relative to the directory of the caller, while the script runs in its own one. A directory that doesn't
            // exist is reported by the request.
            $documentRoot = realpath($documentRoot) ?: (getcwd() ?: '.') . DIRECTORY_SEPARATOR . $documentRoot;
        }

        $documentRoot = rtrim($documentRoot, '/\\');

        // The root of a filesystem keeps its separator: without it, PHP would take it for the current directory
        $this->documentRoot = preg_match('#^(?:[A-Za-z]:)?$#D', $documentRoot) === 1 ? $documentRoot . DIRECTORY_SEPARATOR : $documentRoot;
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
     * @throws InvalidArgumentException When PHP would refuse the request
     * @throws TransportException When PHP can't be started. Some systems only tell it later, with the response.
     * @throws RuntimeException When the document root doesn't exist
     */
    public function start(Request $request, TransferOptions $options = new TransferOptions()): PendingResponse
    {
        $path = Url::parse($request->url)->path;
        $resolver = new ScriptResolver($this->documentRoot, $this->file);

        try {
            $script = $resolver->resolvePath($path);

            if ($script === null) {
                $response = $this->serveStaticFile($request->method, $path, $options->session);

                if ($response !== null) {
                    return PendingResponse::fromResponse($response, $options);
                }

                // Without a front controller, a path that names nothing is a missing file, as for a web server
                $script = $this->file === null ? throw new ScriptNotFoundException($path) : $resolver->resolveFile();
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

        $server = $this->server ??= new BuiltInServer($this->documentRoot, $this->getPhpExecutable(), $this->phpOptions, $this->env);
        $serverParams = ServerParams::fromRequest($request, $script, $this->documentRoot, $this->serverParams);

        return PendingResponse::fromConnection($server->start($request, $script, $serverParams, $options, $this->maxHostConnections), $server);
    }

    /**
     * Request a URL using CLI PHP and return a Response object.
     */
    public function request(string $method, string $url, ?RequestOptions $options = null): Response
    {
        $options ??= RequestOptions::empty();

        // Determine which file to execute based on URL path
        $path = parse_url($url, PHP_URL_PATH);
        $directoryIndex = is_string($path) ? $this->resolveDirectoryIndex($path) : null;

        if ($directoryIndex !== null) {
            // URL points to a directory that has its own index
            $script = $directoryIndex;
        } elseif (is_string($path) && pathinfo($path, PATHINFO_EXTENSION) === 'php') {
            // URL points to a specific PHP file, relative to the document root
            $script = $this->resolveScript(ltrim($path, '/'));
        } else {
            // Like a web server: a file that exists is served before the front controller gets the request
            $staticResponse = is_string($path) ? $this->serveStaticFile(strtoupper($method), $path, [], $this->neverStartedProcess()) : null;

            if ($staticResponse !== null) {
                return $staticResponse;
            }

            if ($this->file === null) {
                throw new RuntimeException('No file to execute: the client was constructed with a null $file and the URL does not point to a .php file.');
            }

            // Use the default configured file
            $script = $this->resolveScript($this->file);
        }

        if ($script === null) {
            // Like a web server: the process is never started for a script that doesn't exist or is outside the document root
            return new Response(
                statusCode: 404,
                headers: ['Content-Type: text/plain; charset=UTF-8'],
                content: "File not found.\n",
                session: [],
                reasonPhrase: 'Not Found',
                process: $this->neverStartedProcess(),
            );
        }

        [$scriptName, $scriptFilename, $scriptRealPath] = $script;

        $process = new Process(
            command: [
                $this->getPhpExecutable(),
                '-d', sprintf('auto_prepend_file=%s', __DIR__ . '/Runtime/bootstrap.php'),
                '-d', sprintf('disable_functions=%s', implode(',', self::PHP_DISABLED_FUNCTIONS)),
                // Absolute path: it starts with a directory separator, so the PHP binary can't read it as an option
                $scriptRealPath,
            ],
            cwd: $this->documentRoot,
        );

        // Removed once the request is over, whatever happens
        $temporaryFiles = [];

        try {
            return $this->run($process, $method, $url, $options, $scriptName, $scriptFilename, $temporaryFiles);
        } finally {
            foreach ($temporaryFiles as $temporaryFile) {
                // Silenced: the script may have moved or deleted it
                @unlink($temporaryFile);
            }
        }
    }

    /**
     * Build the request for the script, run it and read its response.
     *
     * @param list<string> $temporaryFiles Receives the temporary files created for the request, which the caller removes
     * @param-out list<string> $temporaryFiles
     */
    private function run(
        Process $process,
        string $method,
        string $url,
        RequestOptions $options,
        string $scriptName,
        string $scriptFilename,
        array &$temporaryFiles,
    ): Response {
        // Prepare request parameters and content based on body options
        $parameters = [];
        $content = null;
        $contentType = null;
        $formBody = null;
        $uploadedFiles = [];

        if (! empty($options->formParams)) {
            // Form parameters - will be available in $_POST
            $parameters = $options->formParams;
            $contentType = 'application/x-www-form-urlencoded';
        } elseif ($options->json !== null) {
            // JSON payload - will be available via php://input
            $content = json_encode($options->json, JSON_THROW_ON_ERROR);
            $contentType = 'application/json';
        } elseif ($options->body !== null) {
            // Raw body content - will be available via php://input
            $content = $options->body;

            if (strtoupper($method) === 'POST' && self::hasFormContentType($options->headers)) {
                // Like PHP, which does it for POST only - will also be available in $_POST
                // parse_str() stops at a null byte, and ";" can be one of the separators of arg_separator.input
                $formBody = strtr($content, [
                    "\0" => '%00',
                    ';' => '%3B',
                ]);
                // What the globals handler sees. Silenced: the max_input_vars of this process is not the one that counts
                @parse_str($formBody, $parameters);
            }
        } elseif (! empty($options->multipart)) {
            // Multipart form data - files go to $_FILES, fields to $_POST
            [$uploadedFiles, $postFields] = $this->processMultipart($options->multipart, $temporaryFiles);
            $parameters = $postFields;
            $contentType = 'multipart/form-data';
        }

        $request = SymfonyRequest::create(
            uri: $url,
            method: $method,
            parameters: $parameters,
            server: [
                'DOCUMENT_ROOT' => $this->documentRoot,
                'SCRIPT_NAME' => $scriptName,
                'SCRIPT_FILENAME' => $scriptFilename,
                'PHP_SELF' => $scriptName,
            ],
            // Never null: Request::getContent() would then read the php://input of the calling process
            content: $content ?? ''
        );

        // Add uploaded files from multipart data
        foreach ($uploadedFiles as $name => $uploadedFile) {
            $request->files->set($name, $uploadedFile);
        }

        // Apply headers from options if provided
        if (! empty($options->headers)) {
            $request->headers->add($options->headers);
        }

        // Set Content-Type if determined from body options and not already set by user
        if ($contentType !== null && ! isset($options->headers['Content-Type'])) {
            $request->headers->set('Content-Type', $contentType);
        }

        // Apply HTTP Basic Authentication if provided and Authorization header not already set
        if (is_array($options->basicAuth) && ! $request->headers->has('Authorization')) {
            [$username, $password] = $options->basicAuth;
            $credentials = base64_encode($username . ':' . $password);
            $request->headers->set('Authorization', 'Basic ' . $credentials);
        }

        // Apply Bearer Token Authentication if provided and Authorization header not already set
        if (is_string($options->bearerToken) && ! $request->headers->has('Authorization')) {
            $request->headers->set('Authorization', 'Bearer ' . $options->bearerToken);
        }

        // PHP reads the credentials in the header. Request::create() has set those of the URL, which the header given by
        // the caller replaces
        foreach (['PHP_AUTH_USER', 'PHP_AUTH_PW'] as $name) {
            $request->server->remove($name);
            $request->headers->remove($name);
        }

        $request->server->add(self::parseAuthorizationHeader($request->headers->get('Authorization') ?? ''));

        // Apply User-Agent if provided and not already set by user
        if (is_string($options->userAgent) && ! isset($options->headers['User-Agent'])) {
            $request->headers->set('User-Agent', $options->userAgent);
        }

        // Apply cookies: those of the options come first, because PHP keeps the first value of a name
        $cookieHeader = implode('; ', array_filter([
            self::buildCookieHeader($options->cookies),
            $request->headers->get('Cookie') ?? '',
        ], static fn (string $header): bool => $header !== ''));

        if ($cookieHeader !== '') {
            $request->headers->set('Cookie', $cookieHeader);
        }

        $request->cookies->replace(self::parseCookieHeader($cookieHeader));

        // Merge query parameters from options if provided
        // RequestOptions query params override URL query params for duplicate keys
        if (! empty($options->query)) {
            $request->query->add($options->query);
        }

        $globals = $this->getGlobals($request, $options->session);

        if ($formBody !== null) {
            if (($globals['_POST'] ?? null) === $parameters) {
                // The script's PHP parses the form again
                unset($globals['_POST']);
            } else {
                // The globals handler changed the form
                $formBody = null;
            }
        }

        // The status, headers and session come back through this file rather than the output, so that nothing the
        // script prints can change them. tempnam() creates it readable by the current user only.
        $metadataFile = tempnam(sys_get_temp_dir(), 'http_cli_metadata_');

        if ($metadataFile === false) {
            throw new RuntimeException('Failed to create the temporary file for the response metadata');
        }

        $temporaryFiles[] = $metadataFile;

        // Serialize globals data for STDIN transmission
        try {
            $process->setInput(serialize([
                'globals' => $globals,
                // Parsed there because of max_input_vars, which can have another value
                'formBody' => $formBody,
                'metadataFile' => $metadataFile,
                // Not the "cwd" of the process: a relative path to the PHP binary starts from there
                'workingDirectory' => realpath(dirname($scriptFilename)),
            ]));
        } catch (Exception $e) {
            throw new RuntimeException('Failed to serialize globals data: ' . $e->getMessage(), 0, $e);
        }

        if ($options->timeout !== null) {
            $process->setTimeout($options->timeout);
        }

        try {
            $process->mustRun();
            $output = $process->getOutput();
        } catch (ProcessTimedOutException $e) {
            $message = 'The process timed out';
            if ($e->isIdleTimeout()) {
                $message = 'The process timed out while idle';
            }

            throw new Exception($message);
        } catch (ProcessFailedException $e) {
            $output = $e->getProcess()->getOutput();
        }

        [$statusCode, $headers, $session] = $this->readMetadata($metadataFile, $process->getExitCode());

        return new Response(
            statusCode: $statusCode,
            headers: $headers,
            content: $output,
            session: $session,
            errorOutput: $process->getErrorOutput(),
            process: $process,
        );
    }

    /**
     * Answer a request for a static file of the document root, without starting PHP.
     *
     * @param string $path Path of the request URL
     * @param array<string, mixed>|null $session The one of the response: no script changes it
     * @return Response|null Null when static files are not enabled, or when this request isn't one for a file they
     *                       serve: the front controller then gets it, as it always did
     */
    private function serveStaticFile(string $method, string $path, ?array $session, ?Process $process = null): ?Response
    {
        if ($this->staticFiles === null || ! in_array($method, ['GET', 'HEAD'], true)) {
            return null;
        }

        $file = $this->staticFiles->resolve($this->documentRootRealPath(), $path);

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
            process: $process,
        );
    }

    /**
     * The process of a response that didn't need one.
     */
    private function neverStartedProcess(): Process
    {
        return new Process([$this->getPhpExecutable()], $this->documentRoot);
    }

    /**
     * Resolve the document root. Every path a request leads to is resolved after this call.
     */
    private function documentRootRealPath(): string
    {
        // realpath() answers from a cache that PHP keeps for realpath_cache_ttl seconds. A directory replaced by a
        // symbolic link since the last request would still look like a directory: the path would be checked as it
        // was, then opened as it is.
        clearstatcache(true);

        $documentRootRealPath = realpath($this->documentRoot);

        if ($documentRootRealPath === false || ! is_dir($documentRootRealPath)) {
            throw new RuntimeException(sprintf('The document root "%s" does not exist or is not a directory.', $this->documentRoot));
        }

        return $documentRootRealPath;
    }

    /**
     * Find the "index.php" of the directory a request path points to, as a web server does before it hands the request
     * to the front controller.
     *
     * @param string $path Path of the request URL
     * @return array{string, string, string}|null Same as resolveScript(), or null when the path isn't one of a directory
     *                                            whose index is a file inside the document root
     */
    private function resolveDirectoryIndex(string $path): ?array
    {
        if (! str_ends_with($path, '/')) {
            return null;
        }

        // The index gets every check of a script requested by its name
        $script = $this->resolveScript(ltrim($path, '/') . 'index.php');

        if ($script === null || $script[0] === '/index.php') {
            // The document root itself runs the configured file, whatever its name is
            return null;
        }

        return $script;
    }

    /**
     * Resolve the script to execute, confined to the document root.
     *
     * The path is first normalized lexically ("." and ".." segments, repeated separators), as a web server does with the
     * request path, so that SCRIPT_NAME and SCRIPT_FILENAME match what it would set. The result is then resolved with
     * realpath(), so that a symbolic link can't lead outside the document root either.
     *
     * @param string $file Path relative to the document root, or absolute filesystem path
     * @return array{string, string, string}|null [scriptName, scriptFilename, realPath], or null when the script
     *                                            doesn't exist, isn't a file, or is outside the document root
     */
    private function resolveScript(string $file): ?array
    {
        $documentRootRealPath = $this->documentRootRealPath();

        if (str_contains($file, "\0")) {
            return null;
        }

        $normalizeSeparators = static fn (string $path): string => DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
        $file = $normalizeSeparators($file);

        // An absolute filesystem path must start with the document root
        if (str_starts_with($file, '/') || preg_match('#^[A-Za-z]:/#', $file) === 1) {
            $relativePath = null;

            foreach ([$this->documentRoot, $documentRootRealPath] as $prefix) {
                $prefix = rtrim($normalizeSeparators($prefix), '/') . '/';

                if (str_starts_with($file, $prefix)) {
                    $relativePath = substr($file, strlen($prefix));
                    break;
                }
            }

            if ($relativePath === null) {
                return null;
            }
        } else {
            $relativePath = $file;
        }

        $segments = PathSegments::normalize($relativePath);

        if ($segments === null || $segments === []) {
            // Above the document root, or the document root itself
            return null;
        }

        $relativePath = implode('/', $segments);
        $scriptFilename = $this->documentRoot . '/' . $relativePath;
        $realPath = realpath($scriptFilename);

        if (
            $realPath === false
            || ! is_file($realPath)
            || ! str_starts_with($realPath, rtrim($documentRootRealPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return ['/' . $relativePath, $scriptFilename, $realPath];
    }

    /**
     * Read the status, headers and session that the child process wrote to the metadata file.
     *
     * Objects other than stdClass, which has no methods, are not instantiated in the calling process: they come back as
     * __PHP_Incomplete_Class, which serializes back to the original object when the session is passed to the next
     * request.
     *
     * @return array{int, list<string>, array<string, mixed>} [statusCode, headers, session]
     */
    private function readMetadata(string $metadataFile, ?int $exitCode): array
    {
        // Missing or invalid metadata means the script ended abnormally: don't let it look like a success
        $defaults = [500, [], []];

        $serializedMetadata = @file_get_contents($metadataFile);

        if ($serializedMetadata === false || $serializedMetadata === '') {
            // The process ended before its shutdown function could write them, or that function failed
            return $defaults;
        }

        $metadata = @unserialize($serializedMetadata, [
            'allowed_classes' => [stdClass::class],
        ]);

        if (
            ! is_array($metadata)
            || ! isset($metadata['status'], $metadata['headers'], $metadata['session'], $metadata['complete'])
            || ! is_int($metadata['status'])
            || ! is_array($metadata['headers'])
            || ! is_string($metadata['session'])
            || ! is_bool($metadata['complete'])
        ) {
            return $defaults;
        }

        // A fatal error while PHP was shutting down stops everything before the metadata is complete. The exit code alone
        // can't tell it, a script may call exit(255). Nor can the metadata, since exit() in a destructor also leaves it
        // incomplete.
        $endedWithFatalError = ! $metadata['complete'] && $exitCode === 255;

        // An enum the calling process can't load makes the whole session unreadable. The page itself is fine, so it keeps
        // its status and headers.
        $session = @unserialize($metadata['session'], [
            'allowed_classes' => [stdClass::class],
        ]);
        /** @var array<string, mixed> $session */
        $session = is_array($session) ? $session : [];

        return [
            $endedWithFatalError && $metadata['status'] === 200 ? 500 : $metadata['status'],
            array_values(array_filter($metadata['headers'], is_string(...))),
            $session,
        ];
    }

    /**
     * Build PHP superglobals from the Symfony Request object
     *
     * @see https://github.com/symfony/http-foundation/blob/c0a241555575343b434f552580f0bbe9dd652ad7/Request.php#L504-L540
     *
     * @param array<string, mixed> $sessionData Session data to populate $_SESSION
     * @return array{
     *     _ENV: array<string, mixed>,
     *     _GET: array<string, mixed>,
     *     _POST: array<string, mixed>,
     *     _COOKIE: array<string, string>,
     *     _FILES: array<string, mixed>,
     *     _SESSION: array<string, mixed>,
     *     _SERVER: array<string, mixed>,
     *     _RAW_INPUT: string,
     *     _REQUEST?: array<mixed>,
     * }
     */
    private function getGlobals(SymfonyRequest $request, array $sessionData = []): array
    {
        // Update QUERY_STRING in server array based on current query parameters
        $request->server->set('QUERY_STRING', SymfonyRequest::normalizeQueryString(http_build_query($request->query->all(), '', '&')));

        $globals = [
            '_ENV' => [],
            '_GET' => $request->query->all(),
            '_POST' => $request->request->all(),
            '_COOKIE' => $request->cookies->all(),
            '_FILES' => self::toPhpFiles($request->files->all()),
            '_SESSION' => $sessionData,
            '_SERVER' => $request->server->all(),
            '_RAW_INPUT' => $request->getContent(), // For php://input simulation
        ];

        foreach ($request->headers->all() as $key => $value) {
            // PHP turns a name made of digits into an integer key
            $key = strtoupper(str_replace('-', '_', (string) $key));
            if ($key === 'PROXY') {
                // The same as PHP-FPM and "php -S": this header never becomes HTTP_PROXY
                continue;
            }
            if (\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $globals['_SERVER'][$key] = implode(', ', $value);
            } else {
                $globals['_SERVER']['HTTP_' . $key] = implode(', ', $value);
            }
        }

        // What the handler sees. The script's $_REQUEST is built again by its own PHP process, with its ini and from the
        // $_GET, $_POST and $_COOKIE the handler leaves, unless the handler changed _REQUEST itself.
        $builtRequest = RequestSuperglobal::build($globals['_GET'], $globals['_POST'], $globals['_COOKIE'], RequestSuperglobal::order());
        $globals['_REQUEST'] = $builtRequest;

        $this->globalsHandler?->handle($globals);

        // A handler may also have removed it
        if (($globals['_REQUEST'] ?? null) === $builtRequest) {
            unset($globals['_REQUEST']);
        }

        return $globals;
    }

    /**
     * The variables PHP itself sets from an Authorization header. AUTH_TYPE and REMOTE_USER come from the web server.
     *
     * @return array<string, string>
     */
    private static function parseAuthorizationHeader(string $header): array
    {
        if (strncasecmp($header, 'Digest ', 7) === 0) {
            return [
                'PHP_AUTH_DIGEST' => substr($header, 7),
            ];
        }

        if (strncasecmp($header, 'Basic ', 6) !== 0) {
            return [];
        }

        // PHP ignores the characters that are not base64, and stops at a null byte
        [$credentials] = explode("\0", (string) base64_decode(substr($header, 6)));

        if (! str_contains($credentials, ':')) {
            return [];
        }

        [$user, $password] = explode(':', $credentials, 2);

        // PHP leaves out an empty password, but not an empty user
        return [
            'PHP_AUTH_USER' => $user,
        ] + ($password === '' ? [] : [
            'PHP_AUTH_PW' => $password,
        ]);
    }

    /**
     * @param array<mixed> $cookies Values not encoded, as the script gets them in $_COOKIE
     */
    private static function buildCookieHeader(array $cookies): string
    {
        $query = http_build_query($cookies, '', '&', PHP_QUERY_RFC3986);

        // Neither null nor an empty array has a value to send
        if ($query === '') {
            return '';
        }

        return implode('; ', array_map(static function (string $pair): string {
            [$name, $value] = explode('=', $pair, 2) + ['', ''];

            // PHP decodes the values of the cookies, not their names
            return rawurldecode($name) . '=' . $value;
        }, explode('&', $query)));
    }

    /**
     * Read a Cookie header like PHP does to fill $_COOKIE.
     *
     * @return array<mixed>
     */
    private static function parseCookieHeader(string $header): array
    {
        $pairs = [];
        $knownNames = [];

        foreach (explode(';', $header) as $cookie) {
            [$name, $value] = explode('=', ltrim($cookie, " \t\n\r\v\f"), 2) + ['', ''];
            // parse_str() changes the names as PHP does for cookies, but it also decodes them, and "+" in the values
            $pair = rawurlencode($name) . '=' . rawurlencode(rawurldecode($value));
            parse_str($pair, $parsed);
            $key = array_key_first($parsed);

            // PHP keeps the first value of a repeated name, except inside an array
            if ($key === null || (isset($knownNames[$key]) && ! is_array($parsed[$key]))) {
                continue;
            }

            $knownNames[$key] = true;
            $pairs[] = $pair;
        }

        parse_str(implode('&', $pairs), $cookies);

        return $cookies;
    }

    /**
     * Whether PHP would read the body as a form: the type is compared in any case and without its parameters.
     *
     * @param array<string, string|list<string>> $headers
     */
    private static function hasFormContentType(array $headers): bool
    {
        $contentType = (new HeaderBag($headers))->get('Content-Type') ?? '';

        return strtolower(substr($contentType, 0, strcspn($contentType, ';, '))) === 'application/x-www-form-urlencoded';
    }

    /**
     * Turn the request's UploadedFile objects into the array $_FILES holds
     * under a web server. The objects can't be serialized for the child
     * process, and the script expects the native shape anyway.
     *
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    private static function toPhpFiles(array $files): array
    {
        $phpFiles = [];

        foreach ($files as $name => $file) {
            if ($file instanceof UploadedFile) {
                $phpFiles[$name] = [
                    'name' => $file->getClientOriginalName(),
                    'full_path' => $file->getClientOriginalPath(),
                    'type' => $file->getClientMimeType(),
                    'tmp_name' => $file->getPathname(),
                    'error' => $file->getError(),
                    'size' => (int) $file->getSize(),
                ];
            }
        }

        return $phpFiles;
    }

    /**
     * Process multipart parts into uploaded files and form fields
     *
     * Parts with a 'filename' key are treated as file uploads and written to temp files.
     * Parts without 'filename' are treated as regular form fields.
     *
     * @param list<array{name: string, contents: string, filename?: string, headers?: array<string, string>}> $parts
     * @param list<string> $temporaryFiles Receives the temporary files written for the uploads, which the caller removes
     * @param-out list<string> $temporaryFiles
     * @return array{array<string, UploadedFile>, array<string, string>} [files, fields]
     */
    private function processMultipart(array $parts, array &$temporaryFiles): array
    {
        $files = [];
        $fields = [];

        foreach ($parts as $part) {
            $name = $part['name'];

            if (isset($part['filename'])) {
                // File upload - write contents to temp file
                $tmpFile = tempnam(sys_get_temp_dir(), 'http_cli_upload_');

                if ($tmpFile === false) {
                    throw new RuntimeException('Failed to create temporary file for upload');
                }

                $temporaryFiles[] = $tmpFile;

                file_put_contents($tmpFile, $part['contents']);

                // Detect MIME type from headers or file contents
                $mimeType = 'application/octet-stream';
                if (isset($part['headers']['Content-Type'])) {
                    $mimeType = $part['headers']['Content-Type'];
                } elseif (function_exists('mime_content_type')) {
                    $detectedType = mime_content_type($tmpFile);
                    if ($detectedType !== false) {
                        $mimeType = $detectedType;
                    }
                }

                $files[$name] = new UploadedFile(
                    path: $tmpFile,
                    originalName: $part['filename'],
                    mimeType: $mimeType,
                    error: UPLOAD_ERR_OK,
                    test: true
                );
            } else {
                // Regular form field
                $fields[$name] = $part['contents'];
            }
        }

        return [$files, $fields];
    }

    /**
     * Get PHP executable path and memoize it.
     */
    private function getPhpExecutable(): string
    {
        return $this->phpExecutable ??= $this->getPhpExecutableAuto();
    }

    private function getPhpExecutableAuto(): string
    {
        $finder = new PhpExecutableFinder();
        $phpPath = $finder->find(true);

        if ($phpPath === false) {
            throw new RuntimeException('Unable to find PHP executable');
        }

        return $phpPath;
    }
}
