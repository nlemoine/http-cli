<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Symfony;

use LogicException;
use n5s\HttpCli\Client;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\PendingResponse;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * What MockHttpClient reads to make a response, once the script is over. The redirects are part of it.
 *
 * @internal
 */
final class PendingMockResponse implements ResponseInterface
{
    /**
     * The current request, null once the last one is over
     */
    private ?PendingResponse $response = null;

    private ?Throwable $exception = null;

    private int $statusCode = 0;

    /**
     * The header lines of every response, each one after its status line
     *
     * @var list<string>
     */
    private array $responseHeaders = [];

    /**
     * @var array<string, list<string>> The ones of the last response, by lowercase name
     */
    private array $headers = [];

    private string $content = '';

    /**
     * The error output of every response
     */
    private string $debug = '';

    private readonly float $startTime;

    private float $totalTime = 0.0;

    /**
     * Seconds that the previous requests have taken, without the wait for their turns
     */
    private float $duration = 0.0;

    private float $lastActivityTime = 0.0;

    /**
     * @param float $timeout Seconds without anything received. CliTransport applies it: any response that Symfony waits
     *                       for at the same time counts.
     * @param float $maxDuration Seconds for the request and the ones of its redirects, without the wait for their turns.
     *                           0 for no limit.
     * @param bool $isDecoded Whether a compressed body is given as the script has written it before its compression
     */
    public function __construct(
        private readonly CliTransport $transport,
        public readonly Client $client,
        private readonly RedirectResolver $redirectResolver,
        public readonly float $timeout,
        private readonly float $maxDuration,
        private readonly bool $isDecoded,
    ) {
        $this->startTime = microtime(true);

        try {
            $this->start($redirectResolver->getRequest());
        } catch (Throwable $e) {
            $this->exception = $e;
        }
    }

    /**
     * Whether the last response is there, or what made the request fail
     */
    public function isTerminated(): bool
    {
        return $this->response === null;
    }

    /**
     * Whether PHP is started for the current request: the client can make it wait for its turn
     */
    public function isStarted(): bool
    {
        return $this->response?->getStartTime() !== null;
    }

    public function wait(float $seconds): void
    {
        $this->response?->wait($seconds);
    }

    /**
     * Take the response if the script is over, and follow its redirect.
     */
    public function update(): void
    {
        if ($this->response === null || ! $this->response->isTerminated()) {
            return;
        }

        $time = self::getTime();
        $this->duration += $time - ($this->response->getStartTime() ?? $time);

        try {
            $response = $this->response->getResponse();
            $this->response = null;
            $this->statusCode = $response->getStatusCode();
            $this->responseHeaders = [
                ...$this->responseHeaders,
                rtrim(sprintf('HTTP/1.1 %d %s', $this->statusCode, $response->getReasonPhrase())),
                ...$response->getHeaders(),
            ];
            $this->headers = [];

            if ($response->getErrorOutput() !== '') {
                // As cURL writes what is not a header: the profiler of Symfony makes a command with the headers it finds here
                $this->debug .= '* ' . str_replace("\n", "\n* ", rtrim($response->getErrorOutput())) . "\n";
            }

            foreach ($response->getHeaders() as $header) {
                [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
                $this->headers[strtolower($name)][] = trim($value);
            }

            $request = $this->redirectResolver->resolve($this->statusCode, $this->headers);

            if ($request !== null) {
                $this->start($request);

                return;
            }

            $this->content = $this->decode($this->content);
        } catch (TimeoutException $e) {
            $this->exception = new TransportException(sprintf('Max duration was reached for "%s".', $this->redirectResolver->getRequest()->url), 0, $e);
        } catch (Throwable $e) {
            $this->exception = $e;
        }

        $this->response = null;
        $this->totalTime = microtime(true) - $this->startTime;
    }

    /**
     * @return float In seconds, on the clock of hrtime()
     */
    public function getLastActivityTime(): float
    {
        return max($this->lastActivityTime, $this->response?->getStartTime() ?? 0.0);
    }

    public function getStatusCode(): int
    {
        $this->terminate();

        return $this->statusCode;
    }

    public function getHeaders(bool $throw = true): array
    {
        $this->terminate();

        return $this->headers;
    }

    public function getContent(bool $throw = true): string
    {
        $this->terminate();

        return $this->content;
    }

    /**
     * @return never
     */
    public function toArray(bool $throw = true): array
    {
        throw new LogicException('MockHttpClient reads the content.');
    }

    public function cancel(): void
    {
        $this->response = null;
    }

    public function getInfo(?string $type = null): mixed
    {
        $request = $this->redirectResolver->getRequest();
        $info = [
            'http_code' => $this->statusCode,
            'http_method' => $request->method,
            'url' => $request->url,
            'content_type' => $this->headers['content-type'][0] ?? null,
            'debug' => $this->debug,
            'redirect_count' => $this->redirectResolver->getRedirectCount(),
            'redirect_url' => $this->redirectResolver->getRedirectUrl(),
            'response_headers' => $this->responseHeaders,
            'start_time' => $this->startTime,
            'total_time' => $this->totalTime,
        ];

        return $type === null ? $info : $info[$type] ?? null;
    }

    private function start(Request $request): void
    {
        $this->content = '';
        $this->lastActivityTime = self::getTime();
        // Not $this: a callback that holds what holds the request would keep PHP running
        $content = &$this->content;
        $lastActivityTime = &$this->lastActivityTime;
        $this->response = $this->client->start($request, new TransferOptions(
            // What is left of it can't be 0, which means no limit
            timeout: $this->maxDuration > 0.0 ? max(0.001, $this->maxDuration - $this->duration) : 0.0,
            onHeaders: static function () use (&$lastActivityTime): void {
                $lastActivityTime = self::getTime();
            },
            onBody: static function (string $data) use (&$content, &$lastActivityTime): void {
                $content .= $data;
                $lastActivityTime = self::getTime();
            },
        ));
    }

    /**
     * The transport waits before MockHttpClient reads anything, except when a stream of toStream() is given to stream_select().
     */
    private function terminate(): void
    {
        while ($this->response !== null) {
            $this->transport->select(0.01);
        }

        if ($this->exception !== null) {
            throw $this->exception;
        }
    }

    private function decode(string $content): string
    {
        if (! $this->isDecoded || $content === '' || ($this->headers['content-encoding'][0] ?? null) !== 'gzip' || ! extension_loaded('zlib')) {
            return $content;
        }

        $context = inflate_init(ZLIB_ENCODING_GZIP);
        $decoded = $context === false ? false : @inflate_add($context, $content);

        if ($decoded === false) {
            throw new TransportException(sprintf('Error while processing content unencoding for "%s".', $this->redirectResolver->getRequest()->url));
        }

        return $decoded;
    }

    private static function getTime(): float
    {
        return hrtime(true) / 1e9;
    }
}
