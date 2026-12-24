<?php

declare(strict_types=1);

namespace n5s\HttpCli\DocumentRoot;

/**
 * @internal
 */
final class RealPath
{
    /**
     * As many links as realpath() follows
     */
    private const int MAX_LINKS = 32;

    /**
     * realpath(), with the same result on every system.
     *
     * On Windows, PHP takes the absolute target of a link as it is written: a short name (RUNNER~1) stays in the result.
     */
    public static function resolve(string $path): string|false
    {
        for ($i = 0; $i < self::MAX_LINKS; $i++) {
            $realPath = realpath($path);

            if ($realPath === false || $realPath === $path) {
                return $realPath;
            }

            $path = $realPath;
        }

        return false;
    }
}
