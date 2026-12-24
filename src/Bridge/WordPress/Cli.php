<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\WordPress;

use Closure;
use InvalidArgumentException;
use LogicException;
use n5s\HttpCli\Client;
use n5s\HttpCli\Exception\TimeoutException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;
use n5s\HttpCli\Response\PendingResponse;
use n5s\HttpCli\Response\Response;
use RuntimeException;
use WpOrg\Requests\Exception;
use WpOrg\Requests\Exception\InvalidArgument;
use WpOrg\Requests\HookManager;
use WpOrg\Requests\Hooks;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Transport;
use WpOrg\Requests\Utility\InputValidator;

/**
 * A transport of WordPress Requests that runs the scripts of a Client.
 *
 * It dispatches the hooks "request.progress" and "fsockopen.after_headers" of the transports of Requests, and its own:
 * - cli.before_request, with &$url, &$headers, &$data and &$options
 * - cli.before_send, with &$request, the n5s\HttpCli\Request\Request to send
 * - cli.after_send, with $response, a n5s\HttpCli\Response\Response. Its content is cut by the option "max_bytes", and
 *   empty with "filename".
 * - cli.after_request, with &$headers, the response as Requests parses it, and &$info. Both are empty for a request that
 *   doesn't block.
 */
class Cli implements Transport
{
    /**
     * The last response, as Requests parses it
     */
    public string $headers = '';

    /**
     * What is known of the last request, with some of the names of curl_getinfo()
     *
     * @var array{url: string, http_code: int, total_time: float, method: string, content_length: int, content_type: string, size_download: int, redirect_count: int}|array{}
     */
    public array $info = [];

    private static ?Client $defaultClient = null;

    private readonly Client $httpCliClient;

    /**
     * @param Client|null $httpCliClient The one of setDefaultClient() by default, since Requests creates a transport
     *                                   without arguments when it only has its class
     */
    public function __construct(?Client $httpCliClient = null)
    {
        $this->httpCliClient = $httpCliClient ?? self::$defaultClient ?? throw new LogicException(
            sprintf('The transport needs a client: give it to the constructor, or to %s::setDefaultClient().', self::class)
        );
    }

    public static function setDefaultClient(Client $client): void
    {
        self::$defaultClient = $client;
    }

    /**
     * @param string $file The front controller
     */
    public static function create(string $documentRoot, string $file = 'index.php'): self
    {
        return new self(new Client($documentRoot, $file));
    }

    public static function createFromClient(Client $httpCliClient): self
    {
        return new self($httpCliClient);
    }

    /**
     * @param string|\Stringable $url
     * @param array<string, string> $headers
     * @param string|array<mixed>|null $data The body, or the query of a request that has none
     * @param array<string, mixed> $options The ones of Requests::request()
     * @return string The response with its headers, without its body when it goes to a file. Empty for a request that
     *                doesn't block.
     * @throws InvalidArgument When an argument has another type
     * @throws Exception When there is no response
     */
    public function request($url, $headers = [], $data = [], $options = [])
    {
        if (! InputValidator::is_string_or_stringable($url)) {
            throw InvalidArgument::create(1, '$url', 'string|Stringable', gettype($url));
        }

        if (! is_array($headers)) {
            throw InvalidArgument::create(2, '$headers', 'array', gettype($headers));
        }

        $data ??= '';

        if (! is_array($data) && ! is_string($data)) {
            throw InvalidArgument::create(3, '$data', 'array|string', gettype($data));
        }

        if (! is_array($options)) {
            throw InvalidArgument::create(4, '$options', 'array', gettype($options));
        }

        [, $getResponse] = $this->start((string) $url, $headers, $data, $options);

        return $getResponse();
    }

    /**
     * The requests run at the same time, each one with its own PHP.
     *
     * @param iterable<array-key, array{url: string, headers: array<string, string>, data: string|array<mixed>, options: array<string, mixed>}>&(\ArrayAccess<array-key, mixed>|array<mixed>) $requests
     * @param array<string, mixed> $options Not used: Requests has merged them into the ones of each request
     * @return array<array-key, mixed> What the hooks made of each response, an exception for a request that has none
     * @throws InvalidArgument When an argument has another type
     */
    public function request_multiple($requests, $options)
    {
        if (! InputValidator::has_array_access($requests) || ! InputValidator::is_iterable($requests)) {
            throw InvalidArgument::create(1, '$requests', 'array|ArrayAccess&Traversable', gettype($requests));
        }

        if (! is_array($options)) {
            throw InvalidArgument::create(2, '$options', 'array', gettype($options));
        }

        $responses = [];
        $started = [];

        foreach ($requests as $id => $request) {
            // Keeps the order of the requests, whichever ends first
            $responses[$id] = null;

            try {
                $started[$id] = $this->start((string) $request['url'], $request['headers'], $request['data'], $request['options']);
            } catch (Exception $e) {
                $responses[$id] = $e;
                self::complete($responses[$id], $request, $id);
            }
        }

        while ($started !== []) {
            foreach ($started as $id => [$pending, $getResponse]) {
                if (! $pending->isTerminated()) {
                    continue;
                }

                unset($started[$id]);

                try {
                    $responses[$id] = $getResponse();
                } catch (Exception $e) {
                    $responses[$id] = $e;
                }

                self::complete($responses[$id], $requests[$id], $id);
            }

            if ($started !== []) {
                // It moves all of them, for a short time: another one can be the first to end
                $started[array_key_first($started)][0]->wait(0.01);
            }
        }

        return $responses;
    }

    /**
     * @param array<string, bool> $capabilities
     */
    public static function test($capabilities = [])
    {
        return true;
    }

    /**
     * @param array<string, string> $headers
     * @param string|array<mixed> $data
     * @param array<string, mixed> $options
     * @return array{PendingResponse, Closure(): string} The second one waits, then gives what the transport returns
     * @throws Exception
     */
    private function start(string $url, array $headers, string|array $data, array $options): array
    {
        $this->headers = '';
        $this->info = [];
        $options += Requests::OPTION_DEFAULTS;
        $options['hooks'] ??= new Hooks();
        $options['hooks']->dispatch('cli.before_request', [&$url, &$headers, &$data, &$options]);

        try {
            $request = self::createRequest($url, $headers, $data, $options);
        } catch (InvalidArgumentException $e) {
            throw self::createException($e);
        }

        $options['hooks']->dispatch('cli.before_send', [&$request]);

        try {
            return $options['blocking'] ? $this->startBlocking($request, $options) : $this->startNonBlocking($request, $options['hooks']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            throw self::createException($e);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array{PendingResponse, Closure(): string}
     */
    private function startBlocking(Request $request, array $options): array
    {
        $startTime = hrtime(true);
        $body = '';
        $size = 0;
        $maxBytes = (int) $options['max_bytes'];
        $file = null;

        if ($options['filename']) {
            $file = @fopen((string) $options['filename'], 'wb') ?: throw new Exception(error_get_last()['message'] ?? '', 'fopen');
        }

        $pending = $this->httpCliClient->start($request, new TransferOptions(
            // The cURL transport never waits for less than a second either
            timeout: max((float) $options['timeout'], 1.0),
            onBody: static function (string $data) use ($options, $maxBytes, $file, &$body, &$size): void {
                $options['hooks']->dispatch('request.progress', [$data, $size, $options['max_bytes']]);

                if ($maxBytes !== 0) {
                    // The rest is received too, as the transports of Requests do: the script runs to its end
                    $data = substr($data, 0, max(0, $maxBytes - $size));
                }

                $size += strlen($data);

                if ($file === null) {
                    $body .= $data;
                } else {
                    fwrite($file, $data);
                }
            },
        ));

        return [$pending, function () use ($pending, $request, $options, $startTime, $file, &$body, &$size): string {
            try {
                $response = $pending->getResponse();
            } catch (TransportException $e) {
                throw self::createException($e);
            } finally {
                if ($file !== null) {
                    fclose($file);
                }
            }

            // With the body, which the callback got
            $options['hooks']->dispatch('cli.after_send', [new Response(
                statusCode: $response->getStatusCode(),
                headers: $response->getHeaders(),
                content: $body,
                errorOutput: $response->getErrorOutput(),
                reasonPhrase: $response->getReasonPhrase(),
            )]);

            $headers = implode("\r\n", [
                sprintf('HTTP/1.1 %d %s', $response->getStatusCode(), $response->getReasonPhrase()),
                ...$response->getHeaders(),
            ]);

            preg_match('/^Content-Type:(.*)$/mi', $headers, $contentType);

            if ($file === null) {
                $headers .= "\r\n\r\n" . $body;
            }

            $info = [
                // Without the user and the password, as curl_getinfo() gives it
                'url' => (string) preg_replace('~^([^/]+//)[^/?#]*@~', '$1', $request->url),
                'http_code' => $response->getStatusCode(),
                'total_time' => (hrtime(true) - $startTime) / 1e9,
                'method' => $request->method,
                'content_length' => $size,
                'content_type' => trim($contentType[1] ?? ''),
                'size_download' => $size,
                'redirect_count' => 0,
            ];
            $options['hooks']->dispatch('cli.after_request', [&$headers, &$info]);

            $this->headers = $headers;
            $this->info = $info;

            return $headers;
        }];
    }

    /**
     * The script runs to its end: PHP would stop with the last thing that holds its response.
     *
     * @return array{PendingResponse, Closure(): string}
     */
    private function startNonBlocking(Request $request, HookManager $hooks): array
    {
        // Not with the timeout of the caller, which says how long to wait and not when to stop the script. WordPress gives
        // 0.01 for wp-cron.php.
        $pending = $this->httpCliClient->start($request, new TransferOptions());

        return [$pending, static function () use ($pending, $hooks): string {
            try {
                $hooks->dispatch('cli.after_send', [$pending->getResponse()]);
            } catch (TransportException) {
                // The transports of Requests don't report it either
            }

            $headers = '';
            $info = [];
            $hooks->dispatch('cli.after_request', [&$headers, &$info]);

            return '';
        }];
    }

    /**
     * What the cURL transport sends for the same arguments.
     *
     * @param array<string, string> $headers
     * @param string|array<mixed> $data
     * @param array<string, mixed> $options
     */
    private static function createRequest(string $url, array $headers, string|array $data, array $options): Request
    {
        $data = is_array($data) ? http_build_query($data, '', '&') : $data;
        $type = $options['type'];

        if ($data !== '' && ($options['data_format'] ?? 'body') === 'query') {
            [$url] = explode('#', $url, 2);
            $url .= (str_contains($url, '?') ? '&' : '?') . $data;
            $data = '';
        }

        if (in_array($type, [Requests::HEAD, Requests::TRACE], true)) {
            // They never have a body
            $data = '';
        }

        $defaults = [
            'User-Agent' => $options['useragent'],
            'Accept' => '*/*',
            // Requests can only decompress a whole body, that it has in memory
            'Accept-Encoding' => $options['filename'] || $options['max_bytes'] ? '' : 'deflate, gzip',
            'Connection' => 'close',
            'Content-Type' => $data !== '' || $type === Requests::POST ? 'application/x-www-form-urlencoded' : '',
        ];
        $lines = [];

        foreach (array_diff_ukey($defaults, $headers, strcasecmp(...)) + $headers as $name => $value) {
            // cURL doesn't send a header without a value, this is how a caller removes one of the defaults
            if (trim((string) $value) !== '') {
                $lines[] = [(string) $name, (string) $value];
            }
        }

        $request = self::dispatchAfterHeaders(new Request($type, $url, $lines, $data), $options['hooks']);

        if ($options['proxy'] !== false) {
            // It is for the proxy, which doesn't forward it
            $request = $request->withoutHeader('Proxy-Authorization');
        }

        if (trim((string) (array_change_key_case($headers)['authorization'] ?? 'none')) === '') {
            // The caller wants none, not even the ones of the option or of the URL
            return $request->withoutHeader('Authorization');
        }

        // Only one: the given header, or the option, or the user of the URL. Requests adds the option again after each redirect.
        $authorization = $request->getHeader('Authorization')[0] ?? Url::parse($url)->getAuthorization();

        return $authorization === null ? $request : $request->withHeader('Authorization', $authorization);
    }

    /**
     * The authentication of Requests adds its header in this hook, to the head of the request that the transport without
     * cURL is about to send.
     */
    private static function dispatchAfterHeaders(Request $request, HookManager $hooks): Request
    {
        $head = sprintf("%s %s HTTP/1.1\r\n", $request->method, $request->getRequestTarget());

        foreach ($request->headers as [$name, $value]) {
            $head .= sprintf("%s: %s\r\n", $name, $value);
        }

        $hooks->dispatch('fsockopen.after_headers', [&$head]);
        $headers = [];

        foreach (array_slice(explode("\r\n", rtrim($head, "\r\n")), 1) as $line) {
            [$name, $value] = explode(':', $line, 2) + [
                1 => '',
            ];
            $headers[] = [$name, $value];
        }

        return new Request($request->method, $request->url, $headers, $request->body);
    }

    /**
     * The hooks of a response of request_multiple(), as the cURL transport calls them. Requests parses the response in the
     * first one.
     *
     * @param array<string, mixed> $request
     */
    private static function complete(mixed &$response, array $request, int|string $id): void
    {
        $hooks = $request['options']['hooks'];
        $hooks->dispatch('transport.internal.' . ($response instanceof Exception ? 'parse_error' : 'parse_response'), [&$response, $request]);

        if (! is_string($response)) {
            $hooks->dispatch('multiple.request.complete', [&$response, $id]);
        }
    }

    private static function createException(InvalidArgumentException|RuntimeException $exception): Exception
    {
        return new Exception($exception->getMessage(), $exception instanceof TimeoutException ? 'timeout' : 'httpclient', $exception);
    }
}
