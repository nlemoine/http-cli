<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server\Connection;

use LogicException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use Throwable;

/**
 * One request to a PHP server and its response, on a socket that never blocks. A child class knows the protocol.
 *
 * The server moves it.
 *
 * @internal
 */
abstract class Connection
{
    private const int CHUNK_SIZE = 65536;

    /**
     * Seconds left to the system to open the connection, when the limits of the request are longer. Nothing else goes on
     * meanwhile, but only the port of a server that is busy or far needs more than an instant.
     */
    private const float CONNECT_TIMEOUT = 5.0;

    /**
     * The next bytes to send. Emptied by a server that refuses them.
     */
    protected string $buffer = '';

    /**
     * What the server is told about the size of the body, null for nothing
     */
    protected readonly ?int $contentLength;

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

    private bool $isEnded = false;

    private bool $isInCallback = false;

    private bool $isClosed = false;

    private string $content = '';

    private string $errorOutput = '';

    /**
     * Why the response is not the one of the script, empty when it is
     */
    private string $interruption = '';

    /**
     * @var array<mixed>|null
     */
    private ?array $session = null;

    private ?Throwable $exception = null;

    protected function __construct(
        Request $request,
        private readonly TransferOptions $options,
        private readonly ResponseParser $response,
    ) {
        $this->lastActivityTime = self::getTime();

        if (is_string($request->body)) {
            $this->body = $request->body;
            $length = strlen($request->body);
        } else {
            [$this->body, $length] = self::copyStream($request->body);
        }

        // As HTTP clients do: these methods have a body, even when it is empty
        $this->contentLength = $length > 0 || in_array($request->method, ['POST', 'PUT', 'PATCH'], true) ? $length : null;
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
     * @return resource|null Null when the connection is not open
     */
    public function getSocket()
    {
        return $this->socket;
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
            $this->buffer = $this->encode($this->readBody());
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
            $this->lastActivityTime = self::getTime();
            $this->decode($data);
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
     * Whether the server has ended the request and can take another one. Null when it will not say it.
     */
    public function isServerReady(): ?bool
    {
        return null;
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
     * End a response that nothing completes: the process of the script has died. A web server answers with an error too.
     *
     * @param int|null $exitCode The one of this process, when it is known
     * @throws TransportException When a part of the response is there. The callbacks can throw anything.
     */
    public function interrupt(?int $exitCode = null): void
    {
        if ($this->isStarted()) {
            throw new TransportException('PHP ended in the middle of the response.');
        }

        // The response has nothing else to tell why
        $this->interruption = 'PHP ended before it sent a response' . ($exitCode === null ? '' : ', with the exit code ' . $exitCode) . ".\n";
        $this->receive("HTTP/1.1 500 Internal Server Error\r\n\r\n");
    }

    /**
     * End the request, with its response or with what went wrong.
     *
     * @param array<mixed>|null $session
     */
    public function close(string $errorOutput = '', ?array $session = null, ?Throwable $exception = null): void
    {
        $this->disconnect();
        $this->body = $this->buffer = '';
        $this->errorOutput = $errorOutput;

        if ($this->interruption !== '') {
            $this->errorOutput .= ($errorOutput === '' || str_ends_with($errorOutput, "\n") ? '' : "\n") . $this->interruption;
            // A callback that gives up the request, then throws, closes it twice
            $this->interruption = '';
        }

        $this->session = $session;
        $this->exception = $exception;
        $this->isClosed = true;

        if ($exception instanceof TransportException) {
            $exception->setErrorOutput($this->errorOutput);
        }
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
     * What PHP and the script wrote to the error output, and whether PHP has ended without a response. A request that
     * failed has one too.
     */
    public function getErrorOutput(): string
    {
        return $this->errorOutput;
    }

    /**
     * @param string $data The next bytes of the body, empty at the end
     * @return string The ones to send for them
     */
    abstract protected function encode(string $data): string;

    /**
     * Give what the server has sent to receive(), without what belongs to the protocol.
     *
     * @throws TransportException When it is not a response. The callbacks can throw anything.
     */
    abstract protected function decode(string $data): void;

    /**
     * @param string $address As for stream_socket_client()
     * @throws ConnectException With the error of the system as code
     */
    protected function connect(string $address): void
    {
        if (! function_exists('stream_socket_client')) {
            throw new ConnectException('Could not connect to PHP: the function stream_socket_client() is disabled.');
        }

        $timeout = min(self::CONNECT_TIMEOUT, $this->options->timeout ?: INF, $this->options->idleTimeout ?? INF);
        // The default context could have options for the requests that the application sends elsewhere
        $socket = @stream_socket_client($address, $errorCode, $errorMessage, $timeout, STREAM_CLIENT_CONNECT, stream_context_create());

        if ($socket === false) {
            throw new ConnectException(sprintf('Could not connect to PHP: %s (%s)', $errorMessage, $address), (int) $errorCode);
        }

        stream_set_blocking($socket, false);
        stream_set_chunk_size($socket, self::CHUNK_SIZE);
        $this->socket = $socket;
        $this->lastActivityTime = self::getTime();
    }

    protected function disconnect(): void
    {
        if ($this->socket !== null) {
            fclose($this->socket);
            $this->socket = null;
        }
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

    private static function getTime(): float
    {
        return hrtime(true) / 1e9;
    }
}
