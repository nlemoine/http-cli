<?php

declare(strict_types=1);

namespace n5s\HttpCli\DocumentRoot;

/**
 * @internal
 */
final class PathSegments
{
    /**
     * Resolve the "." and ".." segments and the repeated separators of a path, as a web server does with the request
     * path. Nothing is read from the filesystem.
     *
     * @param string $path Path with "/" as separator, relative to a root it must not leave
     * @return list<string>|null The segments left, or null when the path climbs above its root
     */
    public static function normalize(string $path): ?array
    {
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments === []) {
                    // Above the root
                    return null;
                }

                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * Whether a path names a directory, which a web server answers with its index: it ends with a separator, "." or "..".
     *
     * @param string $path Path with "/" as separator
     */
    public static function isDirectory(string $path): bool
    {
        return preg_match('#(^|/)\.{0,2}$#D', $path) === 1;
    }
}
