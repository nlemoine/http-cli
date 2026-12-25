<?php

declare(strict_types=1);

namespace n5s\HttpCli\Request;

use BackedEnum;
use InvalidArgumentException;
use JsonException;
use Stringable;

/**
 * Encodes the options into a request, as an HTTP client does with its own. PHP then reads it like any other request.
 *
 * @internal
 */
final class RequestFactory
{
    public static function fromOptions(string $method, string $url, RequestOptions $options): Request
    {
        $headers = [];

        foreach ($options->headers as $name => $values) {
            foreach (is_array($values) ? $values : [$values] as $value) {
                // PHP turns a name made of digits into an integer key
                $headers[] = [(string) $name, (string) $value];
            }
        }

        [$body, $contentType] = self::encodeBody($options);
        // A method is case-sensitive for a server, where "post" is not "POST"
        $request = new Request(strtoupper($method), self::appendQuery($url, $options->query), $headers, $body);

        // The boundary is made with the body, the caller can't know it
        if ($options->multipart !== [] && stripos($request->getHeader('Content-Type')[0] ?? '', 'multipart/form-data') === 0) {
            $request = $request->withoutHeader('Content-Type');
        }

        $defaults = [
            'Content-Type' => $contentType,
            'Authorization' => self::encodeAuthorization($url, $options),
            'User-Agent' => $options->userAgent,
        ];

        foreach ($defaults as $name => $value) {
            if ($value !== null && ! $request->hasHeader($name)) {
                $request = $request->withAddedHeader($name, $value);
            }
        }

        // PHP keeps the first value of a name that repeats (the last one inside an array), so the one of the options
        $cookies = [...self::encodeCookies($options->cookies), ...$request->getHeader('Cookie')];

        if ($cookies !== []) {
            // A single header: a server joins two with a comma, which PHP reads as a part of a cookie
            $request = $request->withHeader('Cookie', implode('; ', $cookies));
        }

        return $request;
    }

    /**
     * @return array{string|resource, string|null} [body, content type]
     * @throws InvalidArgumentException
     */
    private static function encodeBody(RequestOptions $options): array
    {
        if ($options->formParams !== []) {
            return [self::buildQuery($options->formParams, PHP_QUERY_RFC1738), 'application/x-www-form-urlencoded'];
        }

        if ($options->json !== null) {
            try {
                return [json_encode($options->json, JSON_THROW_ON_ERROR), 'application/json'];
            } catch (JsonException $e) {
                throw new InvalidArgumentException('The value of "json" can not be encoded: ' . $e->getMessage(), 0, $e);
            }
        }

        if ($options->multipart !== []) {
            return MultipartEncoder::encode($options->multipart);
        }

        return [$options->body ?? '', null];
    }

    /**
     * What the URL already has is kept byte for byte. PHP keeps the last value of a name that repeats, so the one of the
     * options, and merges the values of an array.
     *
     * @param array<string, mixed> $query
     */
    private static function appendQuery(string $url, array $query): string
    {
        $query = self::buildQuery($query, PHP_QUERY_RFC3986);

        if ($query === '') {
            return $url;
        }

        [$url] = explode('#', $url, 2);

        $separator = match (strpos($url, '?')) {
            false => '?',
            strlen($url) - 1 => '',
            default => '&',
        };

        return $url . $separator . $query;
    }

    /**
     * @param array<mixed> $params
     */
    private static function buildQuery(array $params, int $encodingType): string
    {
        return http_build_query(self::castObjects($params), '', '&', $encodingType);
    }

    /**
     * Turn the objects into an array of their public properties, or into a string when they have none, as the HTTP
     * client of Symfony does. http_build_query() drops the ones that only have a string value.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function castObjects(array $values): array
    {
        foreach ($values as $key => $value) {
            if ($value instanceof BackedEnum) {
                // What http_build_query() does since PHP 8.4
                $value = $value->value;
            } elseif (is_object($value)) {
                $properties = get_object_vars($value);
                $value = $properties === [] && $value instanceof Stringable ? (string) $value : $properties;
            }

            $values[$key] = is_array($value) ? self::castObjects($value) : $value;
        }

        return $values;
    }

    private static function encodeAuthorization(string $url, RequestOptions $options): ?string
    {
        if ($options->basicAuth !== null) {
            return 'Basic ' . base64_encode(implode(':', $options->basicAuth));
        }

        if ($options->bearerToken !== null) {
            return 'Bearer ' . $options->bearerToken;
        }

        return Url::parse($url)->getAuthorization();
    }

    /**
     * @param array<mixed> $cookies
     * @param string|null $parent Name of the cookie the array is the value of
     * @return list<string> name=value pairs, an array giving one for each of its values
     */
    private static function encodeCookies(array $cookies, ?string $parent = null): array
    {
        $pairs = [];

        foreach ($cookies as $key => $value) {
            if ($value === null) {
                // As in a form
                continue;
            }

            $name = $parent === null ? (string) $key : "{$parent}[{$key}]";

            if (is_array($value)) {
                array_push($pairs, ...self::encodeCookies($value, $name));

                continue;
            }

            // Refused rather than encoded: PHP decodes the values but not the names
            if (strpbrk($name, '=;') !== false) {
                throw new InvalidArgumentException(sprintf('The cookie name "%s" must not contain "=" or ";".', $name));
            }

            $pairs[] = $name . '=' . rawurlencode((string) $value);
        }

        return $pairs;
    }
}
