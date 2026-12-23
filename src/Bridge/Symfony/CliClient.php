<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Symfony;

use n5s\HttpCli\Client;
use Symfony\Component\HttpClient\HttpClientTrait;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Symfony HttpClient implementation using Client as transport
 *
 * @phpstan-import-type SymfonyOptions from SymfonyToRequestOptionsAdapter
 */
final class CliClient implements HttpClientInterface
{
    use HttpClientTrait;

    /**
     * @var array<string, mixed>
     */
    private array $defaultOptions = self::OPTIONS_DEFAULTS;

    private readonly SymfonyToRequestOptionsAdapter $adapter;

    /**
     * @param array<string, mixed> $defaultOptions Default options for all requests
     */
    public function __construct(
        private readonly Client $httpCliClient,
        array $defaultOptions = []
    ) {
        $this->defaultOptions = array_merge(self::OPTIONS_DEFAULTS, $defaultOptions);
        $this->adapter = new SymfonyToRequestOptionsAdapter();
    }

    /**
     * @param array<string, mixed> $options Symfony HTTP Client options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        /**
         * @var array<int, string>|string $parsedUrl URL components or full URL string
         * @var array<string, mixed> $processedOptions Merged and normalized options
         */
        [$parsedUrl, $processedOptions] = self::prepareRequest($method, $url, $options, $this->defaultOptions, true);

        // Reconstruct URL from parsed components (Symfony parses URLs into arrays)
        $url = is_array($parsedUrl) ? implode('', $parsedUrl) : $parsedUrl;

        if (
            is_string($processedOptions['body'] ?? null)
            && $processedOptions['body'] !== ''
            && ! isset($processedOptions['normalized_headers']['content-type'])
        ) {
            // The type the clients of Symfony send for a body that has none
            $processedOptions['headers'][] = 'Content-Type: application/x-www-form-urlencoded';
        }

        // Use adapter to transform Symfony options to RequestOptions
        $requestOptions = $this->adapter->transform($processedOptions);

        /** @var array<string, mixed> $responseInfo Response metadata for CliResponse */
        $responseInfo = $processedOptions + [
            'url' => $url,
            'method' => $method,
        ];

        try {
            // Execute request using Client with unified RequestOptions
            $response = $this->httpCliClient->request($method, $url, $requestOptions);

            // Wrap in Symfony-compatible response
            return new CliResponse($response, $responseInfo);

        } catch (\Exception $e) {
            // Convert to Symfony transport exception
            throw new class($e->getMessage(), 0, $e) extends \RuntimeException implements TransportExceptionInterface {
                public function __construct(
                    string $message,
                    int $code = 0,
                    ?\Throwable $previous = null
                ) {
                    parent::__construct($message, $code, $previous);
                }
            };
        }
    }

    /**
     * The responses are already complete: they come one after the other, and the timeout doesn't apply.
     */
    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ($responses instanceof ResponseInterface) {
            $responses = [$responses];
        }

        // Each response comes once, and the caller's keys don't matter: they may be strings, have holes or, with a
        // generator, repeat
        $uniqueResponses = [];
        foreach ($responses as $response) {
            if (! $response instanceof CliResponse) {
                throw new \TypeError(sprintf('"%s()" expects responses created by "%s", %s given.', __METHOD__, self::class, get_debug_type($response)));
            }

            $uniqueResponses[spl_object_id($response)] = $response;
        }

        return new ResponseStream((static function () use ($uniqueResponses): \Generator {
            foreach ($uniqueResponses as $response) {
                foreach ($response->chunks() as $chunk) {
                    yield $response => $chunk;
                }
            }
        })());
    }

    /**
     * Override withOptions to handle extra options properly
     *
     * @param array<string, mixed> $options Options to merge with defaults
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->defaultOptions = self::mergeDefaultOptions($options, $this->defaultOptions, true);

        return $clone;
    }

    /**
     * Factory method to create CliClient with document root
     *
     * @param array<string, mixed> $options Default options for all requests
     */
    public static function create(string $documentRoot, array $options = []): self
    {
        $httpCliClient = new Client($documentRoot);
        return new self($httpCliClient, $options);
    }

    /**
     * Factory method to create CliClient with existing Client
     *
     * @param array<string, mixed> $options Default options for all requests
     */
    public static function createFromClient(Client $httpCliClient, array $options = []): self
    {
        return new self($httpCliClient, $options);
    }
}
