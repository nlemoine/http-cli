<?php

declare(strict_types=1);

namespace n5s\HttpCli\Request;

use InvalidArgumentException;

/**
 * @internal
 */
final class Header
{
    /**
     * Check a header line, and remove the spaces and tabs around its value as an HTTP server does when it reads it.
     *
     * A line break in a name or a value would add lines, or a second request, that the caller did not write.
     *
     * @return array{0: string, 1: string}
     */
    public static function normalize(string $name, string $value): array
    {
        if (! self::isToken($name)) {
            throw new InvalidArgumentException(sprintf('Invalid header name "%s".', $name));
        }

        if (strpbrk($value, "\r\n\0") !== false) {
            throw new InvalidArgumentException(sprintf('The value of the header "%s" must not contain a CR, LF or NUL character.', $name));
        }

        return [$name, trim($value, " \t")];
    }

    /**
     * Header names and request methods are both a "token" of the HTTP specification.
     */
    public static function isToken(string $value): bool
    {
        return preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $value) === 1;
    }
}
