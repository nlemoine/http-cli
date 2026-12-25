<?php

declare(strict_types=1);

namespace n5s\HttpCli\Request;

use InvalidArgumentException;

/**
 * Unified HTTP request options - immutable value object
 *
 * @phpstan-type MultipartPart array{name: string, contents: string, filename?: string, headers?: array<string, string>}
 */
final readonly class RequestOptions
{
    /**
     * @param float|null $timeout Seconds for the whole request, 60 by default. 0 for no limit.
     * @param array<string, string|list<string>> $headers Request headers as name => value pairs, or name => list of values when the name repeats
     * @param array<string, mixed> $query Query parameters
     * @param array<string, mixed> $formParams Form parameters, which fill $_POST for a POST only
     * @param list<MultipartPart> $multipart Multipart form data parts
     * @param array{0: string, 1: string}|null $basicAuth Basic auth as [username, password]
     * @param array<string, mixed> $cookies Cookies as name => value pairs, a value may be an array
     * @param array<string, mixed>|null $session What the session of the script holds when it starts it. Null gives an empty
     *                                           one, if the server can give one.
     */
    public function __construct(
        public ?float $timeout = null,
        public array $headers = [],
        public array $query = [],
        public ?string $body = null,
        public mixed $json = null,
        public array $formParams = [],
        public array $multipart = [],
        public ?array $basicAuth = null,
        public ?string $bearerToken = null,
        public ?string $userAgent = null,
        public array $cookies = [],
        public ?array $session = null,
    ) {
        $this->validate();
    }

    /**
     * Create a new builder instance
     */
    public static function create(): RequestOptionsBuilder
    {
        return new RequestOptionsBuilder();
    }

    /**
     * Create empty RequestOptions (for default parameter)
     */
    public static function empty(): self
    {
        return new self();
    }

    /**
     * Validate options for consistency and correctness
     */
    private function validate(): void
    {
        // Timeout validation
        if ($this->timeout !== null && (! is_finite($this->timeout) || $this->timeout < 0)) {
            throw new InvalidArgumentException('The timeout must be a positive number of seconds, or 0 for no limit.');
        }

        // Body options are mutually exclusive
        $bodyOptionCount = 0;
        if ($this->body !== null) {
            $bodyOptionCount++;
        }
        if ($this->json !== null) {
            $bodyOptionCount++;
        }
        if (! empty($this->formParams)) {
            $bodyOptionCount++;
        }
        if (! empty($this->multipart)) {
            $bodyOptionCount++;
        }

        if ($bodyOptionCount > 1) {
            throw new InvalidArgumentException('Only one body option (body, json, formParams, multipart) can be specified');
        }

        if ($this->basicAuth !== null && $this->bearerToken !== null) {
            throw new InvalidArgumentException('Only one of basicAuth and bearerToken can be specified');
        }

        // The types of an array are not checked when it is given
        if ($this->basicAuth !== null && (array_keys($this->basicAuth) !== [0, 1] || ! is_string($this->basicAuth[0]) || ! is_string($this->basicAuth[1]))) {
            throw new InvalidArgumentException('basicAuth must be a list of two strings, the username and the password');
        }
    }
}
