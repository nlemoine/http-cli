<?php

declare(strict_types=1);

namespace n5s\HttpCli\Response;

final readonly class Response
{
    /**
     * @param list<string> $headers Header lines, in their order
     * @param array<string, mixed>|null $session
     */
    public function __construct(
        private int $statusCode,
        private array $headers,
        private string $content,
        private ?array $session = null,
        private string $errorOutput = '',
        private string $reasonPhrase = '',
    ) {
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }

    /**
     * @return list<string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * @return array<string, mixed>|null What the session of the script holds at the end, null when none was given to it
     */
    public function getSession(): ?array
    {
        return $this->session;
    }

    /**
     * What PHP and the script wrote to the error output, such as the messages of error_log(). Only its last megabyte. The
     * last line tells when PHP has ended without a response.
     */
    public function getErrorOutput(): string
    {
        return $this->errorOutput;
    }
}
