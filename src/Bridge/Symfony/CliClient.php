<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Symfony;

use n5s\HttpCli\Client;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\HttpClientTrait;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Symfony HttpClient implementation using Client as transport
 */
final class CliClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;
    use HttpClientTrait {
        HttpClientTrait::withOptions insteadof AsyncDecoratorTrait;
    }

    /**
     * What an option given as null becomes, read by the trait
     *
     * @var array<string, mixed>
     * @phpstan-ignore property.onlyWritten
     */
    private static array $emptyDefaults = self::OPTIONS_DEFAULTS;

    /**
     * The same one for every client: stream() accepts the responses of several clients, as the one of Symfony does
     */
    private static ?CliTransport $transport = null;

    /**
     * @var array<string, mixed>
     */
    private array $defaultOptions = self::OPTIONS_DEFAULTS;

    /**
     * @param array<string, mixed> $defaultOptions Default options for all requests
     */
    public function __construct(
        private readonly Client $httpCliClient,
        array $defaultOptions = []
    ) {
        $this->client = self::$transport ??= new CliTransport();

        if ($defaultOptions !== []) {
            [, $this->defaultOptions] = self::prepareRequest(null, null, $defaultOptions, $this->defaultOptions);
        }
    }

    /**
     * Start a request. Errors come with the response, but the ones of the options.
     *
     * @param array<string, mixed> $options Symfony HTTP Client options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        /**
         * @var array<string, string|null> $parsedUrl
         * @var array<string, mixed> $options
         */
        [$parsedUrl, $options] = self::prepareRequest($method, $url, $options, $this->defaultOptions);

        return new AsyncResponse($this->client, $method, implode('', $parsedUrl), [
            'client' => $this->httpCliClient,
        ] + $options);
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
