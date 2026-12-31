<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Guzzle;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\LazyOpenStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use InflateContext;
use n5s\HttpCli\Client;
use n5s\HttpCli\Exception\ConnectException as HttpCliConnectException;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;
use n5s\HttpCli\Server\PendingResponse;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;
use WeakReference;

/**
 * A request of the handler, with the response that it fills while PHP sends it.
 *
 * GuzzleHttp\Client and its middlewares have already applied the options that change the request.
 *
 * @internal
 */
final class Transfer
{
    /**
     * Bytes that are decoded at once: they can become a thousand times larger
     */
    private const int DECODED_SIZE = 1024;

    private float $startTime = 0.0;

    private ?PendingResponse $pendingResponse = null;

    /**
     * Known as soon as its headers are
     */
    private ?ResponseInterface $response = null;

    /**
     * Why PHP was not started
     */
    private ?Throwable $exception = null;

    /**
     * What the progress callback has thrown, with Guzzle 7
     */
    private ?Throwable $progressException = null;

    private bool $isInCallback = false;

    private int $uploadSize = 0;

    private int $downloadSize = 0;

    private int $downloaded = 0;

    /**
     * How to decode the body, null to leave it as it is
     */
    private ?string $encoding = null;

    private ?InflateContext $inflateContext = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public readonly RequestInterface $request,
        private readonly array $options,
    ) {
    }

    /**
     * It never throws: getResponse() tells what went wrong.
     */
    public function start(Client $client): void
    {
        $this->startTime = self::getTime();
        $sink = $this->getSink();

        try {
            // As in Guzzle: after the script, it would be too late to send the request again
            if (is_string($sink) && ! is_dir(dirname($sink))) {
                throw new RuntimeException(sprintf('Directory %s does not exist for sink value of %s', dirname($sink), $sink));
            }

            $this->pendingResponse = $client->start($this->createRequest(), $this->createTransferOptions());
        } catch (Throwable $e) {
            $this->exception = $e;
        }
    }

    /**
     * @return bool False when it can't be waited for: it is not started, or one of its callbacks is running
     */
    public function wait(float $seconds): bool
    {
        if ($this->pendingResponse === null || $this->isInCallback) {
            return false;
        }

        $this->pendingResponse->wait($seconds);

        return true;
    }

    public function isInCallback(): bool
    {
        return $this->isInCallback;
    }

    public function isTerminated(): bool
    {
        return $this->exception !== null || $this->pendingResponse?->isTerminated() === true;
    }

    public function cancel(): void
    {
        $this->pendingResponse?->cancel();
        $this->pendingResponse = null;
    }

    /**
     * End a request that is over.
     *
     * @throws GuzzleException When there is no complete response
     * @throws Throwable What the on_stats callback has thrown, or the progress one with Guzzle 7
     */
    public function getResponse(): ResponseInterface
    {
        try {
            $response = $this->finish();
        } catch (Throwable $e) {
            $exception = $this->createException($e);
            $this->invokeStats($exception);

            throw $exception;
        }

        $this->invokeStats();

        return $response;
    }

    private function createRequest(): Request
    {
        $body = $this->request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        // Not StreamWrapper::getResource(): it takes a stream that fails for one that ends
        $copy = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
        Utils::copyToStream($body, $copy);
        $this->uploadSize = $copy->tell();
        $copy->rewind();

        $headers = [];

        foreach ($this->request->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                // PHP turns a name made of digits into an integer key
                $headers[] = [(string) $name, $value];
            }
        }

        $url = (string) $this->request->getUri();
        $request = new Request($this->request->getMethod(), $url, $headers, $copy->detach() ?? '');
        $authorization = Url::parse($url)->getAuthorization();

        return $authorization === null || $request->hasHeader('Authorization')
            ? $request
            : $request->withAddedHeader('Authorization', $authorization);
    }

    private function createTransferOptions(): TransferOptions
    {
        // As in Guzzle, where cURL has no such limit and answers every request that is not streamed
        $idleTimeout = empty($this->options[RequestOptions::STREAM]) ? 0.0 : (float) ($this->options[RequestOptions::READ_TIMEOUT] ?? 0.0);

        // The client keeps the callbacks until the end of the request, and it has to stop when nobody can wait for it any
        // more
        $transfer = WeakReference::create($this);

        return new TransferOptions(
            // 0 is no limit, which is the default of Guzzle
            timeout: (float) ($this->options[RequestOptions::TIMEOUT] ?? 0.0),
            idleTimeout: $idleTimeout === 0.0 ? null : $idleTimeout,
            onHeaders: static fn (int $statusCode, array $lines, string $reasonPhrase) => $transfer->get()?->receiveHeaders($statusCode, $lines, $reasonPhrase),
            onBody: static fn (string $data) => $transfer->get()?->receiveBody($data),
        );
    }

    /**
     * @param list<string> $lines
     */
    private function receiveHeaders(int $statusCode, array $lines, string $reasonPhrase): void
    {
        $this->isInCallback = true;

        try {
            $response = $this->createResponse($statusCode, $lines, $reasonPhrase);
            $this->downloadSize = (int) $response->getHeaderLine('Content-Length');
            $hasBody = $this->request->getMethod() !== 'HEAD' && ! in_array($statusCode, [204, 304], true);
            // Without a body, the sink is left as it is: opening a file would empty it
            $this->response = $this->decodeHeaders($response)->withBody($hasBody ? $this->createSink() : Utils::streamFor(''));

            $this->call(RequestOptions::ON_HEADERS, $this->response, $this->request);
            $this->callProgress();
        } finally {
            $this->isInCallback = false;
        }
    }

    /**
     * @param list<string> $lines
     */
    private function createResponse(int $statusCode, array $lines, string $reasonPhrase): ResponseInterface
    {
        $headers = [];

        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2);
            $headers[$name][] = trim($value);
        }

        try {
            return new Response($statusCode, $headers, reason: $reasonPhrase);
        } catch (Throwable $e) {
            throw new RequestException('An error was encountered while creating the response', $this->request, previous: $e);
        }
    }

    private function receiveBody(string $data): void
    {
        $this->isInCallback = true;
        $this->downloaded += strlen($data);

        try {
            foreach ($this->encoding === null ? [$data] : $this->decode($data) as $part) {
                if ($this->response?->getBody()->write($part) !== strlen($part)) {
                    throw new RuntimeException('Unable to write to stream');
                }
            }

            $this->callProgress();
        } finally {
            $this->isInCallback = false;
        }
    }

    private function finish(): ResponseInterface
    {
        if ($this->exception !== null) {
            throw $this->exception;
        }

        // Throws when the request has failed
        $this->pendingResponse?->getResponse();
        $response = $this->response ?? throw new TransportException('PHP sent no headers.');

        if ($this->inflateContext !== null && (
            inflate_get_status($this->inflateContext) !== ZLIB_STREAM_END
            // Something follows the end of the data
            || inflate_get_read_len($this->inflateContext) !== $this->downloaded
        )) {
            throw new TransportException(sprintf('The body is not one complete block of %s data.', $this->encoding));
        }

        if ($response->getBody()->isSeekable()) {
            $response->getBody()->rewind();
        }

        return $response;
    }

    private function getSink(): mixed
    {
        // Guzzle ignores the sink of a response that it streams
        return empty($this->options[RequestOptions::STREAM]) ? $this->options[RequestOptions::SINK] ?? null : null;
    }

    private function createSink(): StreamInterface
    {
        $sink = $this->getSink();

        if (is_string($sink)) {
            return new LazyOpenStream($sink, 'w+');
        }

        $stream = Utils::streamFor($sink ?? Utils::tryFopen('php://temp', 'w+'));

        if (! is_resource($sink)) {
            return $stream;
        }

        // The caller closes its own resource, not the end of the response
        return FnStream::decorate($stream, [
            'close' => static function () use ($stream): void {
                $stream->detach();
            },
        ]);
    }

    /**
     * What the headers become when the body is decoded, and what decode() needs to do it.
     */
    private function decodeHeaders(ResponseInterface $response): ResponseInterface
    {
        $encoding = strtolower($response->getHeaderLine('Content-Encoding'));

        if (empty($this->options[RequestOptions::DECODE_CONTENT]) || ! in_array($encoding, ['gzip', 'x-gzip', 'deflate'], true)) {
            return $response;
        }

        $this->encoding = $encoding;

        foreach (['Content-Encoding', 'Content-Length'] as $name) {
            if ($response->hasHeader($name)) {
                $response = $response->withHeader('x-encoded-' . strtolower($name), $response->getHeader($name))->withoutHeader($name);
            }
        }

        return $response;
    }

    /**
     * @return iterable<string>
     */
    private function decode(string $data): iterable
    {
        $this->inflateContext ??= inflate_init(match (true) {
            $this->encoding !== 'deflate' => ZLIB_ENCODING_GZIP,
            // What gzcompress() gives, and the specification asks for
            (ord($data[0]) & 0x0F) === 8 => ZLIB_ENCODING_DEFLATE,
            // What gzdeflate() gives: HTTP clients take it too
            default => ZLIB_ENCODING_RAW,
        }) ?: throw new RuntimeException('Unable to decode the body');

        foreach (str_split($data, self::DECODED_SIZE) as $part) {
            if (inflate_get_status($this->inflateContext) === ZLIB_STREAM_END) {
                // PHP would start again with what follows the end of the data. finish() refuses it.
                return;
            }

            $decoded = @inflate_add($this->inflateContext, $part);

            if ($decoded === false) {
                throw new TransportException(sprintf('The body is not valid %s data.', $this->encoding));
            }

            yield $decoded;
        }
    }

    private function callProgress(): void
    {
        // Guzzle 7 ignores what the callback returns
        if ($this->call(RequestOptions::PROGRESS, $this->downloadSize, $this->downloaded, $this->uploadSize, $this->uploadSize) && self::isGuzzle8()) {
            throw $this->createRequestException('The transfer was aborted by the progress callback');
        }
    }

    /**
     * @throws RequestException With what the callback has thrown
     * @throws Throwable What the progress callback has thrown, with Guzzle 7
     */
    private function call(string $option, mixed ...$arguments): mixed
    {
        if (! isset($this->options[$option])) {
            return null;
        }

        try {
            return $this->options[$option](...$arguments);
        } catch (Throwable $e) {
            if ($option === RequestOptions::PROGRESS && ! self::isGuzzle8()) {
                // cURL lets it through
                throw $this->progressException = $e;
            }

            throw $this->createRequestException(sprintf('An error was encountered during the %s event', $option), $e);
        }
    }

    private function invokeStats(?Throwable $exception = null): void
    {
        if (isset($this->options[RequestOptions::ON_STATS])) {
            $this->options[RequestOptions::ON_STATS](new TransferStats(
                $this->request,
                $this->response,
                self::getTime() - $this->startTime,
                $exception,
                [
                    'error_output' => $this->pendingResponse?->getErrorOutput() ?? '',
                ],
            ));
        }
    }

    /**
     * The exception that the cURL handlers give for the same failure.
     */
    private function createException(Throwable $e): Throwable
    {
        if ($e instanceof GuzzleException || $e === $this->progressException) {
            return $e;
        }

        if (! $e instanceof TransportException) {
            return $this->createRequestException($e->getMessage(), $e);
        }

        $isTimeout = $e instanceof TimeoutException;

        if (! self::isGuzzle8()) {
            return $this->response === null || $isTimeout
                ? new ConnectException($e->getMessage(), $this->request, $e)
                : $this->createRequestException($e->getMessage(), $e);
        }

        if ($this->response !== null) {
            $class = $isTimeout ? ResponseTimeoutException::class : ResponseTransferException::class;

            return new $class($e->getMessage(), $this->request, $this->response, $e);
        }

        $class = match (true) {
            // The script has not run: it is safe to send the request again
            $e === $this->exception || $e instanceof HttpCliConnectException => ConnectException::class,
            $isTimeout => NetworkTimeoutException::class,
            default => NetworkException::class,
        };

        return new $class($e->getMessage(), $this->request, $e);
    }

    private function createRequestException(string $message, ?Throwable $previous = null): RequestException
    {
        return match (true) {
            $this->response === null => new RequestException($message, $this->request, previous: $previous),
            self::isGuzzle8() => new ResponseException($message, $this->request, $this->response, $previous),
            default => new RequestException($message, $this->request, $this->response, $previous),
        };
    }

    /**
     * Guzzle 8 has classes of its own for a timeout, and for a failure after the headers.
     */
    private static function isGuzzle8(): bool
    {
        return class_exists(ResponseException::class);
    }

    private static function getTime(): float
    {
        return hrtime(true) / 1e9;
    }
}
