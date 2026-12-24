<?php

declare(strict_types=1);

namespace n5s\HttpCli\Bridge\Symfony;

use DateTimeZone;
use InvalidArgumentException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\Url;
use Symfony\Component\HttpClient\HttpClientTrait;

/**
 * The requests that follow a redirect, as the clients of Symfony send them. Only on the same host: the document root
 * would answer in the place of another site.
 *
 * @internal
 */
final class RedirectResolver
{
    use HttpClientTrait;

    /**
     * The scheme of the first request, the only one that gets its credentials. The host and the port never change.
     */
    private readonly string $scheme;

    /**
     * The first request, without the headers that make no sense any more for the next one
     */
    private Request $template;

    private bool $hasCredentials = true;

    /**
     * @var array<string, array{pair: string, path: string, isSecure: bool}>
     */
    private array $cookies = [];

    private int $redirectCount = 0;

    private ?string $redirectUrl = null;

    public function __construct(
        private Request $request,
        private readonly int $maxRedirects,
    ) {
        $this->template = $request;
        $this->scheme = Url::parse($request->url)->scheme;
    }

    /**
     * The last request to send
     */
    public function getRequest(): Request
    {
        return $this->request;
    }

    public function getRedirectCount(): int
    {
        return $this->redirectCount;
    }

    /**
     * Where the last response redirects to, null when it was followed or when there is none
     */
    public function getRedirectUrl(): ?string
    {
        return $this->redirectUrl;
    }

    /**
     * @param array<string, list<string>> $headers The ones of the response, by lowercase name
     * @return Request|null Null when the response is the last one
     */
    public function resolve(int $statusCode, array $headers): ?Request
    {
        // curl ignores the empty ones
        $location = array_values(array_filter($headers['location'] ?? [], static fn (string $location): bool => $location !== ''))[0] ?? null;

        if ($statusCode < 300 || $statusCode >= 400 || $location === null) {
            return null;
        }

        try {
            $target = self::parseUrl($location);
            $redirectUrl = implode('', self::resolveUrl($target, self::parseUrl($this->request->url)));
            $url = Url::parse($redirectUrl);
            $previousUrl = Url::parse($this->request->url);
        } catch (InvalidArgumentException) {
            return null;
        }

        if ($this->redirectCount >= $this->maxRedirects || [$url->host, $url->port] !== [$previousUrl->host, $previousUrl->port]) {
            $this->redirectUrl = $redirectUrl;

            return null;
        }

        $this->storeCookies($headers['set-cookie'] ?? []);

        $method = $this->request->method;
        $body = $this->request->body;

        // As curl and browsers do
        if ($statusCode === 303 || ($method === 'POST' && in_array($statusCode, [301, 302], true))) {
            $method = $method === 'HEAD' ? 'HEAD' : 'GET';
            $body = '';
            $this->template = $this->template->withoutHeader('Content-Type');
        }

        // A relative redirect stays where the previous request was
        if ($target['authority'] !== null) {
            $this->template = $this->template->withoutHeader('Host');
            $this->hasCredentials = $this->scheme === $url->scheme;
        }

        $template = $this->hasCredentials ? $this->template : $this->template->withoutHeader('Authorization')->withoutHeader('Cookie');
        $authorization = $url->getAuthorization();

        if ($authorization !== null) {
            // The URL is in the information of the response, and must not have a password there
            $redirectUrl = (string) preg_replace('~^([^/]+//)[^/?#]*@~', '$1', $redirectUrl);
            $template = $template->withHeader('Authorization', $authorization);
        }

        $this->request = $this->addCookies(new Request($method, $redirectUrl, $template->headers, $body));
        ++$this->redirectCount;

        return $this->request;
    }

    /**
     * As curl does until the last response, for a script that logs in then redirects.
     *
     * @param list<string> $cookies Values of the Set-Cookie headers
     */
    private function storeCookies(array $cookies): void
    {
        $url = Url::parse($this->request->url);

        foreach ($cookies as $cookie) {
            $attributes = [];

            foreach (explode(';', $cookie) as $attribute) {
                $attributes[] = array_pad(array_map(trim(...), explode('=', $attribute, 2)), 2, '');
            }

            [$name, $value] = array_shift($attributes);
            $attributes = array_change_key_case(array_column($attributes, 1, 0));
            $domain = strtolower(ltrim($attributes['domain'] ?? '', '.'));
            // Not a name without a dot: a whole "com" would have it
            $isAccepted = in_array($domain, ['', $url->host], true) || (str_contains($domain, '.') && str_ends_with($url->host, '.' . $domain));

            if ($name === '' || ! $isAccepted) {
                continue;
            }

            $path = $attributes['path'] ?? '';
            $path = str_starts_with($path, '/') ? $path : substr($url->path, 0, max(1, (int) strrpos($url->path, '/')));
            $id = $name . ';' . $path;

            // Plain http can neither set such a cookie nor replace it
            if (! self::isSecure($url) && (isset($attributes['secure']) || ($this->cookies[$id]['isSecure'] ?? false))) {
                continue;
            }

            // The date is in GMT, even when it doesn't say it
            $date = isset($attributes['expires']) ? date_create($attributes['expires'], new DateTimeZone('UTC')) : false;
            $expires = isset($attributes['max-age']) ? time() + (int) $attributes['max-age'] : ($date === false ? null : $date->getTimestamp());

            if ($expires !== null && $expires <= time()) {
                unset($this->cookies[$id]);
            } else {
                $this->cookies[$id] = [
                    'pair' => $name . '=' . $value,
                    'path' => $path,
                    'isSecure' => isset($attributes['secure']),
                ];
            }
        }
    }

    private function addCookies(Request $request): Request
    {
        $url = Url::parse($request->url);
        $cookies = [];
        // The longest path first: PHP keeps the first value of a name
        uasort($this->cookies, static fn (array $a, array $b): int => strlen($b['path']) <=> strlen($a['path']));

        foreach ($this->cookies as ['pair' => $pair, 'path' => $path, 'isSecure' => $isSecure]) {
            if (str_starts_with($url->path . '/', rtrim($path, '/') . '/') && (! $isSecure || self::isSecure($url))) {
                $cookies[] = $pair;
            }
        }

        // One line: PHP joins several ones with a comma, which breaks the values
        return $cookies === [] ? $request : $request->withHeader('Cookie', implode('; ', [...$cookies, ...$request->getHeader('Cookie')]));
    }

    /**
     * As curl does: nobody listens between a machine and itself.
     */
    private static function isSecure(Url $url): bool
    {
        return $url->scheme === 'https' || in_array($url->host, ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
