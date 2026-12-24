<?php

declare(strict_types=1);

namespace n5s\HttpCli;

/**
 * @internal
 */
final class RealPath
{
    /**
     * As many links as realpath() follows
     */
    private const MAX_LINKS = 32;

    /**
     * realpath(), with the same result on every system.
     *
     * On Windows, PHP takes the absolute target of a link as it is written: a short name (RUNNER~1) stays in the result.
     */
    public static function resolve(string $path): string|false
    {
        $links = 0;

        do {
            $previousPath = $path;
            $path = realpath($previousPath);
        } while ($path !== false && $path !== $previousPath && ++$links < self::MAX_LINKS);

        return $path === $previousPath ? $path : false;
    }
}
