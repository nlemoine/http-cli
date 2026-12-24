<?php

declare(strict_types=1);

namespace n5s\HttpCli\Request;

use Closure;
use InvalidArgumentException;

/**
 * What the script never sees of a request: how long to wait for it, what its session holds, who gets the response while
 * it arrives - immutable value object
 */
final readonly class TransferOptions
{
    public const float DEFAULT_TIMEOUT = 60.0;

    /**
     * @param float $timeout Seconds for the whole request, the start of PHP included, but not the time during which the
     *                       client makes it wait for its turn. 0 for no limit.
     * @param float|null $idleTimeout Seconds without anything sent or received, once PHP is started. Null for no limit.
     * @param array<string, mixed>|null $session What the session of the script holds when it starts it. Null leaves the
     *                                           session to PHP, which keeps it for the next requests in its own files.
     * @param Closure(int, list<string>, string): void|null $onHeaders Gets the status, the header lines and the reason
     *                                                               phrase when they arrive
     * @param Closure(string): void|null $onBody Gets each part of the body when it arrives. The response has no content then.
     *                                           PHP gives up a large response, and the request fails, when a callback takes
     *                                           more than ten seconds.
     */
    public function __construct(
        public float $timeout = self::DEFAULT_TIMEOUT,
        public ?float $idleTimeout = null,
        public ?array $session = null,
        public ?Closure $onHeaders = null,
        public ?Closure $onBody = null,
    ) {
        if (! is_finite($timeout) || $timeout < 0.0) {
            throw new InvalidArgumentException('The timeout must be a positive number of seconds, or 0 for no limit.');
        }

        if ($idleTimeout !== null && (! is_finite($idleTimeout) || $idleTimeout <= 0.0)) {
            throw new InvalidArgumentException('The idle timeout must be a positive number of seconds.');
        }
    }
}
