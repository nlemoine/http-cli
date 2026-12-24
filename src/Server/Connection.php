<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use LogicException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;
use Throwable;

/**
 * One request to a PHP server and its response, on a socket that never blocks.
 *
 * The server moves it, see ServerInterface::select().
 *
 * @internal
 */
final class Connection
{
    /**
     * The parser of the built-in server closes the connection without a word after that many bytes.
     */
    private const int MAX_HEAD_SIZE = 80 * 1024;

    private const int CHUNK_SIZE = 65536;

    /**
     * The methods that the built-in server of every supported PHP version knows.
     */
    private const array KNOWN_METHODS = [
        'GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL',
        'COPY', 'MOVE', 'LOCK', 'UNLOCK', 'REPORT', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'M-SEARCH', 'NOTIFY', 'SUBSCRIBE',
        'UNSUBSCRIBE', 'SEARCH', 'MKCALENDAR',
    ];

    /**
     * They describe how a client sends the body, which is decided here.
     */
    private const array TRANSFER_HEADERS = ['content-length', 'transfer-encoding', 'expect'];

    private ?float $startTime = null;

    private float $lastActivityTime;

    /**
     * @var resource|null
     */
    private $socket;

    /**
     * @var string|resource
     */
    private $body;

    /**
     * Bytes of a string body that are already in the buffer
     */
    private int $bodyOffset = 0;

    /**
     * The next bytes to send. Emptied by a server that refuses them.
     */
    private string $buffer;

    private bool $isEnded = false;

    private bool $isInCallback = false;

    private bool $isClosed = false;

    private readonly ResponseParser $response;

    private string $content = '';

    private string $errorOutput = '';

    /**
     * @var array<mixed>|null
     */
    private ?array $session = null;

    private ?Throwable $exception = null;

    /**
     * @param string $secret First segment of the path. The server refuses a request without it.
     */
    public function __construct(
        Request $request,
        string $secret,
        private readonly TransferOptions $options,
    ) {
        $this->lastActivityTime = self::getTime();
        $this->response = new ResponseParser($request->method);

        if (is_string($request->body)) {
            $this->body = $request->body;
            $length = strlen($request->body);
        } else {
            [$this->body, $length] = self::copyStream($request->body);
        }

        $this->buffer = self::getHead($request, $secret, $length);

        if (strlen($this->buffer) > self::MAX_HEAD_SIZE) {
            throw new InvalidArgumentException(sprintf(
                'The request line and the headers must not be longer than %d bytes, %d given.',
                self::MAX_HEAD_SIZE,
                strlen($this->buffer)
            ));
        }
    }

    /**
     * PHP is started for the request: its timeout counts from now on.
     */
    public function startTimer(): void
    {
        $this->startTime = self::getTime();
    }

    /**
     * @return float|null In seconds, on the clock of hrtime(). Null when PHP is not started yet.
     */
    public function getStartTime(): ?float
    {
        return $this->startTime;
    }

    /**
     * @throws ConnectException
     */
    public function open(int $port): void
    {
        // The default context could have options for the requests that the application sends elsewhere
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage, 5, STREAM_CLIENT_CONNECT, stream_context_create());

        if ($socket === false) {
            throw new ConnectException(sprintf('Could not connect to PHP: %s', $errorMessage));
        }

        stream_set_blocking($socket, false);
        stream_set_chunk_size($socket, self::CHUNK_SIZE);
        $this->socket = $socket;
        $this->lastActivityTime = self::getTime();
    }

    /**
     * @return resource|null Null when the connection is not open
     */
    public function getSocket()
    {
        return $this->socket;
    }

    /**
     * The address by which the server names this connection in its log.
     */
    public function getLocalAddress(): string
    {
        return $this->socket === null ? '' : (string) stream_socket_get_name($this->socket, false);
    }

    /**
     * Whether there is something left to write.
     */
    public function isSending(): bool
    {
        return $this->buffer !== '';
    }

    /**
     * Write what the socket accepts.
     */
    public function write(): void
    {
        if ($this->socket === null || $this->buffer === '') {
            return;
        }

        $length = @fwrite($this->socket, $this->buffer);

        if ($length === false) {
            // The server answered, or died, without reading everything: the response tells
            $this->buffer = '';

            return;
        }

        if ($length > 0) {
            $this->lastActivityTime = self::getTime();
        }

        $this->buffer = substr($this->buffer, $length);

        if ($this->buffer === '') {
            $this->buffer = $this->readBody();
        }
    }

    /**
     * Read what the socket has.
     *
     * @throws TransportException When it is not a response. The callbacks can throw anything.
     */
    public function read(): void
    {
        if ($this->socket === null || $this->isEnded) {
            return;
        }

        $data = (string) @fread($this->socket, self::CHUNK_SIZE);

        if ($data !== '') {
            $this->receive($data);
        } elseif (feof($this->socket)) {
            $this->isEnded = true;
            $this->lastActivityTime = self::getTime();
        }
    }

    /**
     * @param string $data The next bytes of the response
     * @throws TransportException When it is not a response. The callbacks can throw anything.
     */
    public function receive(string $data): void
    {
        $this->lastActivityTime = self::getTime();
        $hadHeaders = $this->response->getStatusCode() !== null;
        $body = $this->response->parse($data);
        $statusCode = $this->response->getStatusCode();

        $this->isInCallback = true;

        try {
            if (! $hadHeaders && $statusCode !== null && $this->options->onHeaders !== null) {
                ($this->options->onHeaders)($statusCode, $this->response->getHeaders(), $this->response->getReasonPhrase());
            }

            // The first callback may have given up the request
            if ($body === '' || $this->isClosed) {
                return;
            }

            if ($this->options->onBody !== null) {
                ($this->options->onBody)($body);
            } else {
                $this->content .= $body;
            }
        } finally {
            $this->isInCallback = false;
            // Nothing was read during the callback: it is not known yet whether PHP was silent
            $this->lastActivityTime = self::getTime();
        }
    }

    /**
     * Whether a callback is running. It can use the server for other requests: nothing must be received here meanwhile,
     * the parts of the response would come in the wrong order.
     */
    public function isInCallback(): bool
    {
        return $this->isInCallback;
    }

    /**
     * Whether the server has sent anything.
     */
    public function isStarted(): bool
    {
        return $this->response->isStarted();
    }

    /**
     * Whether the server has closed the connection.
     */
    public function isEnded(): bool
    {
        return $this->isEnded;
    }

    /**
     * @return float Seconds since something was sent or received, the end of the response included
     */
    public function getIdleTime(): float
    {
        return self::getTime() - $this->lastActivityTime;
    }

    /**
     * @throws TimeoutException
     */
    public function checkTimeout(): void
    {
        $timeout = $this->options->timeout;

        if ($timeout > 0.0 && $this->startTime !== null && self::getTime() - $this->startTime > $timeout) {
            throw new TimeoutException(sprintf('The request took more than %s seconds.', $timeout));
        }

        $idleTimeout = $this->options->idleTimeout;

        if ($idleTimeout !== null && $this->socket !== null && $this->getIdleTime() > $idleTimeout) {
            throw new TimeoutException(sprintf('Nothing was sent or received for %s seconds.', $idleTimeout), true);
        }
    }

    /**
     * Check that the response is complete, once the server has closed the connection.
     *
     * @param bool $isBodyOptional Whether the end of the body can be missing
     * @throws TransportException
     */
    public function finish(bool $isBodyOptional = false): void
    {
        $this->response->finish($isBodyOptional);
    }

    /**
     * End the request, with its response or with what went wrong.
     *
     * @param array<mixed>|null $session
     */
    public function close(string $errorOutput = '', ?array $session = null, ?Throwable $exception = null): void
    {
        if ($this->socket !== null) {
            fclose($this->socket);
            $this->socket = null;
        }

        $this->body = $this->buffer = '';
        $this->errorOutput = $errorOutput;
        $this->session = $session;
        $this->exception = $exception;
        $this->isClosed = true;
    }

    /**
     * Whether the request is over, with a response or without one.
     */
    public function isClosed(): bool
    {
        return $this->isClosed;
    }

    /**
     * @throws Throwable What made the request fail, here and in the other methods that give the response
     */
    public function getStatusCode(): int
    {
        return (int) $this->getResponse()->getStatusCode();
    }

    public function getReasonPhrase(): string
    {
        return $this->getResponse()->getReasonPhrase();
    }

    /**
     * @return list<string>
     */
    public function getHeaders(): array
    {
        return $this->getResponse()->getHeaders();
    }

    /**
     * @return string Empty when a callback gets the body
     */
    public function getContent(): string
    {
        $this->getResponse();

        return $this->content;
    }

    /**
     * @return array<mixed>|null What the session of the script holds at the end, null when no session was given
     */
    public function getSession(): ?array
    {
        $this->getResponse();

        return $this->session;
    }

    /**
     * What PHP and the script wrote to the error output. A request that failed has one too.
     */
    public function getErrorOutput(): string
    {
        return $this->errorOutput;
    }

    private function getResponse(): ResponseParser
    {
        if (! $this->isClosed) {
            throw new LogicException('The response is not complete yet.');
        }

        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->response;
    }

    private function readBody(): string
    {
        if (is_string($this->body)) {
            // Removing each part from the string would copy the rest of it every time
            $data = substr($this->body, $this->bodyOffset, self::CHUNK_SIZE);
            $this->bodyOffset += strlen($data);

            return $data;
        }

        return (string) fread($this->body, self::CHUNK_SIZE);
    }

    /**
     * The length has to be known before the first byte is sent, and only reading a stream gives it: the size of a file
     * is not the one of what a filter makes of it.
     *
     * @param resource $stream
     * @return array{resource, int} The copy, and its length
     */
    private static function copyStream($stream): array
    {
        $copy = fopen('php://temp', 'w+');

        if ($copy === false || stream_copy_to_stream($stream, $copy) === false) {
            throw new TransportException('Could not read the body of the request.');
        }

        $length = (int) ftell($copy);
        rewind($copy);

        return [$copy, $length];
    }

    private static function getHead(Request $request, string $secret, int $length): string
    {
        // The server answers with an error to a method it doesn't know. PHP treats PUT the same way: it doesn't parse the
        // body, and the script can read it. The script gets the real method with the server params.
        $method = in_array($request->method, self::KNOWN_METHODS, true) ? $request->method : 'PUT';
        $head = sprintf("%s /%s%s HTTP/1.1\r\n", $method, $secret, $request->getRequestTarget());

        if (! $request->hasHeader('Host')) {
            $head .= sprintf("Host: %s\r\n", self::getDefaultHost($request));
        }

        foreach ($request->headers as [$name, $value]) {
            if (! in_array(strtolower($name), self::TRANSFER_HEADERS, true)) {
                $head .= sprintf("%s: %s\r\n", $name, $value);
            }
        }

        // As HTTP clients do: these methods have a body, even when it is empty
        if ($length > 0 || in_array($request->method, ['POST', 'PUT', 'PATCH'], true)) {
            $head .= sprintf("Content-Length: %d\r\n", $length);
        }

        return $head . "\r\n";
    }

    private static function getDefaultHost(Request $request): string
    {
        $url = Url::parse($request->url);
        $defaultPort = $url->scheme === 'https' ? 443 : 80;

        return in_array($url->port, [null, $defaultPort], true) ? $url->host : $url->host . ':' . $url->port;
    }

    private static function getTime(): float
    {
        return hrtime(true) / 1e9;
    }
}
