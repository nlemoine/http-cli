<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server\Connection;

use n5s\HttpCli\Exception\TransportException;

/**
 * Parses the response of a server while it arrives. The script writes it: nothing in it is trusted.
 *
 * @internal
 */
final class ResponseParser
{
    private const int MAX_HEAD_SIZE = 1024 * 1024;

    /**
     * What the built-in server writes before the headers of the script. There is no Host since PHP 8.6, and no Date when
     * the script sends its own.
     */
    private const string SERVER_HEADERS = '/^(?:Host: [^\r\n]*\r\n)?(?:Date: [^\r\n]*\r\n)?Connection: close(?:\r\n|$)/D';

    private string $head = '';

    private ?int $statusCode = null;

    private string $reasonPhrase = '';

    /**
     * @var list<string>
     */
    private array $headers = [];

    private bool $hasBody = true;

    /**
     * Bytes of the body still to come, null when the response doesn't say it
     */
    private ?int $remainingLength = null;

    /**
     * @param string $method Method of the request
     * @param bool $isStatusLineOptional Whether it is a CGI response: the status is then in a Status header, 200 without one
     */
    public function __construct(
        private readonly string $method,
        private readonly bool $isStatusLineOptional = false,
    ) {
    }

    /**
     * @param string $data The next bytes of the response
     * @return string The ones that belong to the body
     * @throws TransportException
     */
    public function parse(string $data): string
    {
        if ($this->statusCode === null) {
            $this->head .= $data;
            // The empty line is the first one when a CGI response has no header
            [$length, $endLength] = str_starts_with($this->head, "\r\n") ? [0, 2] : [strpos($this->head, "\r\n\r\n"), 4];

            if (($length === false ? strlen($this->head) : $length) > self::MAX_HEAD_SIZE) {
                throw new TransportException(sprintf('PHP sent more than %d bytes of headers.', self::MAX_HEAD_SIZE));
            }

            if ($length === false) {
                return '';
            }

            $data = substr($this->head, $length + $endLength);
            $this->parseHead(substr($this->head, 0, $length));
        }

        if (! $this->hasBody) {
            return '';
        }

        if ($this->remainingLength !== null) {
            // As an HTTP client does: what comes after the length the script announced is not part of the response
            $data = substr($data, 0, $this->remainingLength);
            $this->remainingLength -= strlen($data);
        }

        return $data;
    }

    /**
     * Check that the response is complete, once the server has closed the connection.
     *
     * @param bool $isBodyOptional Whether the end of the body can be missing
     * @throws TransportException
     */
    public function finish(bool $isBodyOptional = false): void
    {
        if ($this->statusCode === null) {
            throw new TransportException('The response ended before the end of its headers.');
        }

        if ($this->hasBody && ! $isBodyOptional && $this->remainingLength > 0) {
            throw new TransportException(sprintf('The response ended %d bytes before the length it announced.', $this->remainingLength));
        }
    }

    /**
     * Whether the server has sent anything.
     */
    public function isStarted(): bool
    {
        return $this->head !== '';
    }

    /**
     * @return int|null Null until the whole head is received
     */
    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }

    /**
     * @return list<string> Header lines as the script sent them, without the ones of the server
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    private function parseHead(string $head): void
    {
        if ($this->isStatusLineOptional) {
            [$statusLine, $lines] = self::splitCgiHead($head);
        } else {
            [$statusLine, $headers] = explode("\r\n", $head, 2) + [
                1 => '',
            ];
            $lines = self::splitLines((string) preg_replace(self::SERVER_HEADERS, '', $headers));
        }

        // The script can write this line itself, with header('HTTP/2 404')
        if (preg_match('#^HTTP/\d(?:\.\d)? ([1-9]\d\d)(?: ([^\r\n\0]*))?$#D', $statusLine, $matches) !== 1) {
            throw new TransportException('PHP sent an invalid status line.');
        }

        $lengths = [];

        foreach ($lines as $line) {
            if (preg_match('/^([!#$%&\'*+.^_`|~0-9A-Za-z-]+):([^\r\n\0]*)$/D', $line, $header) !== 1) {
                throw new TransportException('PHP sent an invalid header line.');
            }

            if (strcasecmp($header[1], 'Content-Length') === 0) {
                $lengths[] = trim($header[2], " \t");
            }
        }

        $this->statusCode = (int) $matches[1];
        $this->reasonPhrase = $matches[2] ?? '';
        $this->headers = $lines;
        $this->hasBody = $this->method !== 'HEAD' && ! in_array($this->statusCode, [204, 304], true);

        if ($lengths !== [] && $this->hasBody) {
            if (count(array_unique($lengths)) !== 1 || ! ctype_digit($lengths[0])) {
                throw new TransportException('PHP sent an invalid Content-Length header.');
            }

            $this->remainingLength = (int) $lengths[0];
        }
    }

    /**
     * @return array{string, list<string>} The status line and the header lines
     */
    private static function splitCgiHead(string $head): array
    {
        $lines = self::splitLines($head);
        $statuses = array_values(preg_grep('/^Status:/i', $lines) ?: []);

        // php-cgi writes a status line instead of the header with cgi.rfc2616_headers, that a script can set
        if (str_starts_with($lines[0] ?? '', 'HTTP/')) {
            $statuses[] = array_shift($lines);
        }

        if (count($statuses) > 1) {
            throw new TransportException('PHP sent an invalid status: there is more than one.');
        }

        return [
            (string) preg_replace('/^Status:[ \t]*/i', 'HTTP/1.1 ', $statuses[0] ?? 'HTTP/1.1 200 OK'),
            array_values(preg_grep('/^Status:/i', $lines, PREG_GREP_INVERT) ?: []),
        ];
    }

    /**
     * @return list<string>
     */
    private static function splitLines(string $lines): array
    {
        return $lines === '' ? [] : explode("\r\n", $lines);
    }
}
