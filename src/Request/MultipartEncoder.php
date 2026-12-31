<?php

declare(strict_types=1);

namespace n5s\HttpCli\Request;

use InvalidArgumentException;
use RuntimeException;

/**
 * Encodes the files and the fields of a form. symfony/mime and guzzlehttp/psr7 do it too, but every user of the library
 * would have to install one of them for this class only.
 *
 * @internal
 *
 * @phpstan-import-type MultipartPart from RequestOptions
 */
final class MultipartEncoder
{
    /**
     * Types of the files that a form usually sends, by extension: the ones of guzzlehttp/psr7, which the library doesn't
     * need for anything else
     */
    private const array CONTENT_TYPES = [
        // Documents
        'css' => 'text/css',
        'csv' => 'text/csv',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'epub' => 'application/epub+zip',
        'htm' => 'text/html',
        'html' => 'text/html',
        'ics' => 'text/calendar',
        'js' => 'text/javascript',
        'json' => 'application/json',
        'md' => 'text/markdown',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'pdf' => 'application/pdf',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'rtf' => 'text/rtf',
        'txt' => 'text/plain',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xml' => 'application/xml',
        // Archives
        '7z' => 'application/x-7z-compressed',
        'gz' => 'application/gzip',
        'rar' => 'application/vnd.rar',
        'tar' => 'application/x-tar',
        'zip' => 'application/zip',
        // Images
        'avif' => 'image/avif',
        'bmp' => 'image/bmp',
        'gif' => 'image/gif',
        'heic' => 'image/heic',
        'heif' => 'image/heif',
        'ico' => 'image/vnd.microsoft.icon',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'webp' => 'image/webp',
        // Audio and video
        'aac' => 'audio/aac',
        'avi' => 'video/x-msvideo',
        'flac' => 'audio/x-flac',
        'm4a' => 'audio/mp4',
        'm4v' => 'video/x-m4v',
        'mkv' => 'video/matroska',
        'mov' => 'video/quicktime',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'mpeg' => 'video/mpeg',
        'mpg' => 'video/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'webm' => 'video/webm',
    ];

    /**
     * Encode the parts as a multipart/form-data body, in a stream so that a large file is not held twice in memory.
     *
     * @param list<MultipartPart> $parts
     * @return array{resource, string} [body, content type]
     * @throws InvalidArgumentException When a part has no name or no contents, or a value of another type, or when PHP could not read it back
     */
    public static function encode(array $parts): array
    {
        $boundary = bin2hex(random_bytes(16));
        $body = fopen('php://temp', 'r+');

        if ($body === false) {
            throw new RuntimeException('Failed to create the temporary stream of the multipart body');
        }

        foreach ($parts as $index => $part) {
            self::checkTypes($index, $part);
            self::write($body, "--{$boundary}\r\n" . implode("\r\n", self::encodeHeaders($part)) . "\r\n\r\n");
            self::write($body, $part['contents']);
            self::write($body, "\r\n");
        }

        self::write($body, "--{$boundary}--\r\n");
        rewind($body);

        return [$body, 'multipart/form-data; boundary=' . $boundary];
    }

    /**
     * The types of an array are not checked when it is given.
     */
    private static function checkTypes(int|string $index, mixed $part): void
    {
        if (! is_array($part)) {
            throw new InvalidArgumentException(sprintf('The part %s must be an array, %s given.', $index, get_debug_type($part)));
        }

        foreach (['name', 'contents', 'filename'] as $key) {
            $value = $part[$key] ?? null;

            if (! is_string($value) && ! ($key === 'filename' && $value === null)) {
                throw new InvalidArgumentException(sprintf('The "%s" of the part %s must be a string, %s given.', $key, $index, get_debug_type($value)));
            }
        }

        $headers = $part['headers'] ?? [];

        if (! is_array($headers)) {
            throw new InvalidArgumentException(sprintf('The "headers" of the part %s must be an array, %s given.', $index, get_debug_type($headers)));
        }

        foreach ($headers as $name => $value) {
            if (! is_string($value)) {
                throw new InvalidArgumentException(sprintf('The header "%s" of the part %s must be a string, %s given.', $name, $index, get_debug_type($value)));
            }
        }
    }

    /**
     * A full disk only gives a warning, and the script would receive a part of the file.
     *
     * @param resource $body
     */
    private static function write($body, string $bytes): void
    {
        if (fwrite($body, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Failed to write the multipart body to its temporary stream');
        }
    }

    /**
     * @param MultipartPart $part
     * @return array<string, string> Header lines by lowercase name: a header of the part wins over the one made here
     */
    private static function encodeHeaders(array $part): array
    {
        $disposition = 'Content-Disposition: form-data; name="' . self::escape($part['name']) . '"';

        if (isset($part['filename'])) {
            $disposition .= '; filename="' . self::escape($part['filename']) . '"';
        }

        $lines = [
            'content-disposition' => $disposition,
        ];

        foreach ($part['headers'] ?? [] as $name => $value) {
            $name = (string) $name;
            $lines[strtolower($name)] = implode(': ', Header::normalize($name, $value));
        }

        if (isset($part['filename'])) {
            // From the name, as the browsers, cURL and Guzzle do: the script sees what they would send
            $extension = strtolower(pathinfo($part['filename'], PATHINFO_EXTENSION));
            $lines['content-type'] ??= 'Content-Type: ' . (self::CONTENT_TYPES[$extension] ?? 'application/octet-stream');
        }

        return $lines;
    }

    /**
     * What browsers, Guzzle and Symfony do with a name. PHP doesn't decode it: the script sees "%22", as it does when
     * they send the file to a web server.
     */
    private static function escape(string $name): string
    {
        // PHP reads a backslash before the closing quote as an escaped quote, and stops at a NUL character
        if (str_ends_with($name, '\\') || str_contains($name, "\0")) {
            throw new InvalidArgumentException(sprintf('The name "%s" of a part or a file must not end with a backslash nor contain a NUL character.', $name));
        }

        return str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $name);
    }
}
