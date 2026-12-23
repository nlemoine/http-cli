<?php

declare(strict_types=1);

namespace n5s\HttpCli\Request;

use InvalidArgumentException;

/**
 * An HTTP request as it goes on the wire - immutable value object
 *
 * Nothing is added to what the caller gives. Whatever could change the structure of the request, such as a line break in
 * a header, is refused.
 *
 * It has the methods of a PSR-7 request but is not one: PSR-7 implementations add a Host header, group the lines of a
 * name that repeats and rewrite the URL, so the script would not see the request that was given.
 */
final readonly class Request
{
    /**
     * Without the spaces and tabs around the values, which are not part of them
     *
     * @var list<array{0: string, 1: string}>
     */
    public array $headers;

    /**
     * @param string $method Sent as given, it is case-sensitive
     * @param string $url A http or https URL, or only its path, which is then on http://localhost
     * @param list<array{0: string, 1: string}> $headers Header lines as [name, value], in the order they are sent. A name may repeat.
     * @param string|resource $body Body bytes. A stream is read from its position to its end, and shared with the copies made by the with*() methods.
     */
    public function __construct(
        public string $method,
        public string $url,
        array $headers = [],
        public mixed $body = '',
    ) {
        if (! Header::isToken($method)) {
            throw new InvalidArgumentException(sprintf('Invalid request method "%s".', $method));
        }

        Url::parse($url);

        $lines = [];

        foreach ($headers as $line) {
            if (! is_array($line) || ! array_is_list($line) || count($line) !== 2 || ! is_string($line[0]) || ! is_string($line[1])) {
                throw new InvalidArgumentException('Each header line must be a [name, value] array of two strings.');
            }

            $lines[] = Header::normalize(...$line);
        }

        $this->headers = $lines;

        if (! is_string($body) && (! is_resource($body) || get_resource_type($body) !== 'stream')) {
            throw new InvalidArgumentException(sprintf('The body must be a string or a stream, %s given.', get_debug_type($body)));
        }
    }

    /**
     * The path and the query of the URL as the caller wrote them. Only the bytes that would break the request line are
     * encoded.
     */
    public function getRequestTarget(): string
    {
        $url = Url::parse($this->url);
        $target = $url->path . ($url->query === null ? '' : '?' . $url->query);

        return (string) preg_replace_callback(
            '/[^\x21-\x7E]/',
            static fn (array $matches): string => rawurlencode($matches[0]),
            $target
        );
    }

    /**
     * Replace every line of that name, whatever its case.
     */
    public function withHeader(string $name, string $value): self
    {
        return $this->withoutHeader($name)->withAddedHeader($name, $value);
    }

    public function withAddedHeader(string $name, string $value): self
    {
        return new self($this->method, $this->url, [...$this->headers, [$name, $value]], $this->body);
    }

    public function withoutHeader(string $name): self
    {
        $headers = [];

        foreach ($this->headers as $line) {
            if (strcasecmp($line[0], $name) !== 0) {
                $headers[] = $line;
            }
        }

        return new self($this->method, $this->url, $headers, $this->body);
    }

    public function hasHeader(string $name): bool
    {
        return $this->getHeader($name) !== [];
    }

    /**
     * @return list<string> The value of each line of that name, whatever its case
     */
    public function getHeader(string $name): array
    {
        $values = [];

        foreach ($this->headers as [$lineName, $value]) {
            if (strcasecmp($lineName, $name) === 0) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param string|resource $body
     */
    public function withBody(mixed $body): self
    {
        return new self($this->method, $this->url, $this->headers, $body);
    }
}
