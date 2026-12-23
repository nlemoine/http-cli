<?php

declare(strict_types=1);

namespace n5s\HttpCli\Runtime;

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
}
