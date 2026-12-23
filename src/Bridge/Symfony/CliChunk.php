<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Symfony;

use Symfony\Contracts\HttpClient\ChunkInterface;

/**
 * A part of a CliResponse. Symfony has the same classes, but they are internal to its component.
 *
 * @internal
 */
final readonly class CliChunk implements ChunkInterface
{
    private function __construct(
        private int $offset = 0,
        private string $content = '',
        private bool $first = false,
        private bool $last = false,
    ) {
    }

    public static function first(): self
    {
        return new self(first: true);
    }

    public static function content(string $content): self
    {
        return new self(content: $content);
    }

    public static function last(int $offset): self
    {
        return new self(offset: $offset, last: true);
    }

    public function isTimeout(): bool
    {
        return false;
    }

    public function isFirst(): bool
    {
        return $this->first;
    }

    public function isLast(): bool
    {
        return $this->last;
    }

    /**
     * Null rather than an empty array, which Symfony's decorators take for a 1xx response.
     */
    public function getInformationalStatus(): null
    {
        return null;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    public function getError(): ?string
    {
        return null;
    }
}
