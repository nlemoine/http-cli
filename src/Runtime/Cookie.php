<?php

declare(strict_types=1);

namespace n5s\HttpCli\Runtime;

use ArgumentCountError;
use ValueError;

/**
 * Cookies sent by the script, with the checks and the format of PHP.
 */
final class Cookie
{
    /**
     * @param array<string, string|bool> $attributes In the order to write them, those that are empty or false are left out
     */
    public static function format(string $name, string $value, array $attributes): string
    {
        $cookie = $name . '=' . $value;

        foreach ($attributes as $attribute => $attributeValue) {
            if ($attributeValue === true) {
                $cookie .= '; ' . $attribute;
            } elseif ($attributeValue !== false && $attributeValue !== '') {
                $cookie .= '; ' . $attribute . '=' . $attributeValue;
            }
        }

        return $cookie;
    }

    public static function formatDate(int $timestamp): string
    {
        return gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';
    }

    /**
     * Does what setcookie() and setrawcookie() do.
     *
     * @param 'setcookie'|'setrawcookie' $function
     * @param int $argumentCount Number of arguments the script gave to the function
     * @param array<mixed>|int|null $expiresOrOptions
     */
    public static function send(
        string $function,
        int $argumentCount,
        ?string $name,
        ?string $value,
        array|int|null $expiresOrOptions,
        ?string $path,
        ?string $domain,
        ?bool $secure,
        ?bool $httpOnly
    ): bool {
        self::reportNullArguments($function, [
            'string $name' => $name,
            'string $value' => $value,
            'array|int $expires_or_options' => $expiresOrOptions,
            'string $path' => $path,
            'string $domain' => $domain,
            'bool $secure' => $secure,
            'bool $httponly' => $httpOnly,
        ]);

        $options = [
            'expires' => 0,
            'path' => (string) $path,
            'domain' => (string) $domain,
            'secure' => (bool) $secure,
            'httponly' => (bool) $httpOnly,
            'samesite' => '',
            'partitioned' => false,
        ];

        if (! is_array($expiresOrOptions)) {
            $options['expires'] = (int) $expiresOrOptions;
        } elseif ($argumentCount > 3) {
            throw new ArgumentCountError("{$function}(): Expects exactly 3 arguments when argument #3 (\$expires_or_options) is an array");
        } else {
            $options = self::readOptions($function, $expiresOrOptions, $options);
        }

        $name = (string) $name;
        $value = (string) $value;
        self::validate($function, $name, $value, $options);

        if ($value === '') {
            // An empty value deletes the cookie, whatever the date given
            $value = 'deleted';
            $options['expires'] = 1;
        } elseif ($function === 'setcookie') {
            $value = rawurlencode($value);
        }

        $cookie = self::format($name, $value, [
            'expires' => $options['expires'] > 0 ? self::formatDate($options['expires']) : '',
            'Max-Age' => $options['expires'] > 0 ? (string) max(0, $options['expires'] - time()) : '',
            'path' => $options['path'],
            'domain' => $options['domain'],
            'secure' => $options['secure'],
            'HttpOnly' => $options['httponly'],
            'SameSite' => $options['samesite'],
            'Partitioned' => $options['partitioned'],
        ]);

        // Never replaces another cookie, even one with the same name
        HeaderHandler::getInstance()->header('Set-Cookie: ' . $cookie, false);

        // The only character of a header that PHP refuses here and that the checks above let through
        return ! str_contains($cookie, "\0");
    }

    /**
     * The functions of PHP accept null for these arguments, with a deprecation, where a function written in PHP throws.
     * This code can only raise E_USER_DEPRECATED, so it is hidden or shown as the script asks for E_DEPRECATED. The error
     * handler of the script is called in both cases, as PHP does.
     *
     * @param array<string, mixed> $arguments By type and name
     */
    private static function reportNullArguments(string $function, array $arguments): void
    {
        $position = 0;

        foreach ($arguments as $argument => $value) {
            ++$position;

            if ($value === null) {
                [$type, $name] = explode(' ', $argument);
                $level = error_reporting();
                error_reporting(($level & E_DEPRECATED) !== 0 ? $level | E_USER_DEPRECATED : $level & ~E_USER_DEPRECATED);

                try {
                    trigger_error("{$function}(): Passing null to parameter #{$position} ({$name}) of type {$type} is deprecated", E_USER_DEPRECATED);
                } finally {
                    error_reporting($level);
                }
            }
        }
    }

    /**
     * @param array<mixed> $given
     * @param array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string, partitioned: bool} $options
     * @return array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string, partitioned: bool}
     */
    private static function readOptions(string $function, array $given, array $options): array
    {
        foreach ($given as $key => $value) {
            if (is_int($key)) {
                throw new ValueError("{$function}(): option array cannot have numeric keys");
            }

            $option = strtolower($key);

            if ($option === 'partitioned' && PHP_VERSION_ID < 80500) {
                $option = null;
            }

            // Any type is accepted
            switch ($option) {
                case 'expires':
                    $options['expires'] = (int) $value;
                    break;
                case 'path':
                case 'domain':
                case 'samesite':
                    $options[$option] = (string) $value;
                    break;
                case 'secure':
                case 'httponly':
                case 'partitioned':
                    $options[$option] = (bool) $value;
                    break;
                default:
                    throw new ValueError("{$function}(): option \"{$key}\" is invalid");
            }
        }

        return $options;
    }

    /**
     * @param array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string, partitioned: bool} $options
     */
    private static function validate(string $function, string $name, string $value, array $options): void
    {
        $forbidden = ",; \t\r\n\013\014";
        $forbiddenNames = '",", ";", " ", "\t", "\r", "\n", "\013", or "\014"';

        $error = match (true) {
            $name === '' => 'Argument #1 ($name) ' . (PHP_VERSION_ID < 80400 ? 'cannot' : 'must not') . ' be empty',
            strpbrk($name, '=' . $forbidden) !== false => 'Argument #1 ($name) cannot contain "=", ' . $forbiddenNames,
            $function === 'setrawcookie' && strpbrk($value, $forbidden) !== false => 'Argument #2 ($value) cannot contain ' . $forbiddenNames,
            strpbrk($options['path'], $forbidden) !== false => '"path" option cannot contain ' . $forbiddenNames,
            strpbrk($options['domain'], $forbidden) !== false => '"domain" option cannot contain ' . $forbiddenNames,
            // 10000-01-01
            $options['expires'] >= 253402300800 => '"expires" option cannot have a year greater than 9999',
            $options['partitioned'] && ! $options['secure'] => '"partitioned" option cannot be used without "secure" option',
            PHP_VERSION_ID >= 80600 && ! in_array(strtolower($options['samesite']), ['', 'strict', 'lax', 'none'], true) => '"samesite" option must be "Strict", "Lax", "None", or ""',
            default => null,
        };

        if ($error !== null) {
            throw new ValueError("{$function}(): {$error}");
        }
    }
}
