<?php

declare(strict_types=1);

namespace n5s\HttpCli\Request;

use InvalidArgumentException;

/**
 * The parts of a request URL, still percent-encoded as the caller wrote them. parse_url() is not used: it replaces the
 * control characters, and takes "//path" for a host.
 *
 * @internal
 */
final readonly class Url
{
    private function __construct(
        public string $scheme,
        public ?string $userInfo,
        public string $host,
        public ?int $port,
        public string $path,
        public ?string $query,
    ) {
    }

    /**
     * The fragment is dropped, it never leaves an HTTP client.
     *
     * @param string $url A http or https URL, or only the path of one, starting with "/", on http://localhost
     */
    public static function parse(string $url): self
    {
        if (strpbrk($url, "\r\n\0") !== false) {
            throw new InvalidArgumentException('The URL must not contain a CR, LF or NUL character.');
        }

        $authority = '~^(https?)://(?:([^/?#]*)@)?(\[[0-9a-f:.]+]|[^/?#@:\[\]\x00-\x20\x7F]+)(?::(\d*))?(?=[/?#]|$)~iD';

        if (preg_match($authority, $url, $matches, PREG_UNMATCHED_AS_NULL) === 1) {
            [$start, $scheme, $userInfo, $host, $port] = $matches;
            $target = substr($url, strlen((string) $start));
        } elseif (str_starts_with($url, '/')) {
            [$scheme, $userInfo, $host, $port] = ['http', null, 'localhost', null];
            $target = $url;
        } else {
            throw new InvalidArgumentException('The URL must be a valid http or https URL, or a path starting with "/".');
        }

        if ((int) $port > 65535) {
            throw new InvalidArgumentException('The port of the URL must not be greater than 65535.');
        }

        [$target] = explode('#', $target, 2);
        $parts = explode('?', $target, 2);

        return new self(
            strtolower((string) $scheme),
            $userInfo,
            strtolower((string) $host),
            (string) $port === '' ? null : (int) $port,
            $parts[0] === '' ? '/' : $parts[0],
            $parts[1] ?? null,
        );
    }

    /**
     * The Host header that an HTTP client sends for the URL.
     */
    public function getHostHeader(): string
    {
        $defaultPort = $this->scheme === 'https' ? 443 : 80;

        return in_array($this->port, [null, $defaultPort], true) ? $this->host : $this->host . ':' . $this->port;
    }

    /**
     * The Authorization header that an HTTP client sends for the user and the password of a URL. Null without them.
     */
    public function getAuthorization(): ?string
    {
        if ($this->userInfo === null) {
            return null;
        }

        return 'Basic ' . base64_encode(rawurldecode($this->userInfo) . (str_contains($this->userInfo, ':') ? '' : ':'));
    }
}
