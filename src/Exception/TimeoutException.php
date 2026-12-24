<?php

declare(strict_types=1);

namespace n5s\HttpCli\Exception;

/**
 * PHP was stopped because the request reached one of its limits.
 */
final class TimeoutException extends TransportException
{
    public function __construct(
        string $message,
        private readonly bool $isIdle = false,
    ) {
        parent::__construct($message);
    }

    /**
     * Whether nothing was received for too long, or the whole request was too long.
     */
    public function isIdle(): bool
    {
        return $this->isIdle;
    }
}
