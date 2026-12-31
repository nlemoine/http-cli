<?php

declare(strict_types=1);

namespace n5s\HttpCli\DocumentRoot;

use InvalidArgumentException;
use RuntimeException;

/**
 * Lets the client answer a request for a file of the document root that isn't a PHP script, as a web server does
 * before it hands the request to the front controller.
 *
 * The content types are an allow list: a file is served only if its extension is one of them. A PHP script, a backup
 * of one or a configuration file is therefore never sent as text, whatever the case of its name. Hidden files and
 * directories (a name starting with a dot) are never served either, except ".well-known".
 *
 * Symbolic links are followed as long as the file they lead to is inside the document root or one of the allowed
 * roots. The file they lead to must pass the same extension and hidden file rules as the request path.
 *
 * A directory gives its "index.html", with the same rules, unless it has an "index.php": this script runs first.
 *
 * Names are compared byte for byte with the entries of each directory, as a case-sensitive filesystem does. The rules
 * above are checked on names: they would mean nothing on a filesystem that opens the same file under several names.
 */
final readonly class StaticFiles
{
    /**
     * Content-Type header value by lowercase file extension.
     */
    public const array DEFAULT_CONTENT_TYPES = [
        // Documents
        'html' => 'text/html; charset=UTF-8',
        'htm' => 'text/html; charset=UTF-8',
        'css' => 'text/css; charset=UTF-8',
        'js' => 'text/javascript; charset=UTF-8',
        'mjs' => 'text/javascript; charset=UTF-8',
        'txt' => 'text/plain; charset=UTF-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'xml' => 'application/xml',
        'pdf' => 'application/pdf',
        'wasm' => 'application/wasm',
        // Images
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'bmp' => 'image/bmp',
        // Fonts
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
        // Audio and video
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'ogv' => 'video/ogg',
    ];

    private const string WELL_KNOWN = '.well-known';

    private const string SCRIPT_EXTENSION = 'php';

    private const string DIRECTORY_INDEX = 'index.html';

    /**
     * @var list<string>
     */
    private array $allowedRoots;

    /**
     * @var array<string, string>
     */
    private array $contentTypes;

    /**
     * @param list<string> $allowedRoots Directories, besides the document root, that a symbolic link found in the
     *                                   document root may lead to: the project root when "public/bundles" links to
     *                                   "vendor/", a shared uploads directory, etc. Absolute paths, written as they
     *                                   are on disk: a relative one depends on the working directory of each request.
     * @param array<array-key, string> $contentTypes Content-Type header value by file extension. Only these
     *                                               extensions are served, and "php" can't be one of them.
     */
    public function __construct(
        array $allowedRoots = [],
        array $contentTypes = self::DEFAULT_CONTENT_TYPES,
    ) {
        foreach ($allowedRoots as $allowedRoot) {
            if ($allowedRoot === '') {
                // realpath('') is the current working directory
                throw new InvalidArgumentException('An allowed root cannot be an empty string.');
            }
        }

        $this->allowedRoots = array_values($allowedRoots);

        $normalizedContentTypes = [];
        foreach ($contentTypes as $extension => $contentType) {
            $extension = strtolower(ltrim((string) $extension, '.'));

            if ($extension === '' || $contentType === '') {
                throw new InvalidArgumentException('A content type needs a file extension and a value.');
            }

            if (str_contains($extension, '.')) {
                // "tar.gz" would never match: the extension of "a.tar.gz" is "gz"
                throw new InvalidArgumentException(sprintf('"%s" is not a file extension: an extension has no dot.', $extension));
            }

            if ($extension === self::SCRIPT_EXTENSION) {
                // The client runs "name.php" and nothing else: "name.PHP" would be sent as text, and on a
                // case-insensitive filesystem it is the same file
                throw new InvalidArgumentException('PHP scripts are executed: "php" cannot be a static file extension.');
            }

            self::checkContentType($extension, $contentType);
            $normalizedContentTypes[$extension] = $contentType;
        }

        $this->contentTypes = $normalizedContentTypes;
    }

    /**
     * Find the file a request path points to, if it can be served.
     *
     * @internal
     *
     * @param string $documentRootRealPath Resolved path of the document root
     * @param string $path Path of the request URL, still percent-encoded
     * @param bool $hasFrontController Whether a script is the index of the document root itself
     * @return array{string, string}|null [realPath, contentType], or null when no file can be served for this path
     */
    public function resolve(string $documentRootRealPath, string $path, bool $hasFrontController = true): ?array
    {
        $roots = $this->roots($documentRootRealPath);

        // Decoded once, before any check: every check is made on the name the filesystem will see
        $path = rawurldecode($path);

        if (str_contains($path, "\0")) {
            return null;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('\\', '/', $path);
        }

        $segments = PathSegments::normalize($path);

        if ($segments === null || ($segments === [] && $hasFrontController) || self::hasHiddenSegment($segments)) {
            return null;
        }

        if (PathSegments::isDirectory($path)) {
            $segments[] = self::DIRECTORY_INDEX;
        }

        $contentType = $this->contentTypes[self::extension(implode('/', $segments))] ?? null;

        if ($contentType === null) {
            return null;
        }

        // The checks above were made on the names of the request. A filesystem that ignores case, or some characters,
        // opens ".auth.json" under other names, and realpath() returns the name it was given, not the one on disk
        if (! self::namesAreOnDisk($documentRootRealPath, $segments)) {
            return null;
        }

        $requestedPath = $documentRootRealPath . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        $realPath = RealPath::resolve($requestedPath);

        if ($realPath === false || ! is_file($realPath)) {
            return null;
        }

        if ($realPath === $requestedPath) {
            // No symbolic link on the way: the file is in the document root, under the names already checked
            return [$realPath, $contentType];
        }

        // A symbolic link with an allowed name must not give access to a file that would be refused under its own name
        if (! isset($this->contentTypes[self::extension(basename($realPath))])) {
            return null;
        }

        foreach ($roots as $root) {
            $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

            if (! str_starts_with($realPath, $prefix)) {
                continue;
            }

            $relativeSegments = explode(DIRECTORY_SEPARATOR, substr($realPath, strlen($prefix)));

            // The target of a link is a name someone wrote too: it gets the same checks as the request path
            if (! self::hasHiddenSegment($relativeSegments) && self::namesAreOnDisk($root, $relativeSegments)) {
                return [$realPath, $contentType];
            }
        }

        return null;
    }

    /**
     * The directories a served file can be in: the document root, then the allowed roots.
     *
     * Resolved for each request rather than once, so that a root that is itself a symbolic link (the "current" release
     * of a deployment) can be pointed elsewhere while the client lives. The client empties the realpath cache of PHP
     * before each request: realpath() would otherwise keep answering with the previous target.
     *
     * @return list<string>
     */
    private function roots(string $documentRootRealPath): array
    {
        $roots = [$documentRootRealPath];

        foreach ($this->allowedRoots as $allowedRoot) {
            $realPath = RealPath::resolve($allowedRoot);

            if ($realPath === false || ! is_dir($realPath)) {
                throw new RuntimeException(sprintf('The allowed root "%s" does not exist or is not a directory.', $allowedRoot));
            }

            $roots[] = $realPath;
        }

        return $roots;
    }

    /**
     * The types of an array are not checked when it is given.
     */
    private static function checkContentType(string $extension, mixed $contentType): void
    {
        if (! is_string($contentType)) {
            throw new InvalidArgumentException(sprintf('The content type of "%s" must be a string, %s given.', $extension, get_debug_type($contentType)));
        }

        if (strpbrk($contentType, "\r\n\0") !== false) {
            throw new InvalidArgumentException(sprintf('The content type of "%s" must not contain a CR, LF or NUL character.', $extension));
        }
    }

    /**
     * @param list<string> $segments
     */
    private static function hasHiddenSegment(array $segments): bool
    {
        foreach ($segments as $segment) {
            if (str_starts_with($segment, '.') && $segment !== self::WELL_KNOWN) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether each segment is, byte for byte, an entry of the directory the previous ones lead to.
     *
     * @param list<string> $segments
     */
    private static function namesAreOnDisk(string $directory, array $segments): bool
    {
        foreach ($segments as $segment) {
            if (! self::hasEntry($directory, $segment)) {
                return false;
            }

            $directory .= DIRECTORY_SEPARATOR . $segment;
        }

        return true;
    }

    private static function hasEntry(string $directory, string $name): bool
    {
        // Silenced: not a directory, or one that can't be listed
        $handle = @opendir($directory);

        if ($handle === false) {
            return false;
        }

        try {
            while (($entry = readdir($handle)) !== false) {
                if ($entry === $name) {
                    return true;
                }
            }
        } finally {
            closedir($handle);
        }

        return false;
    }

    private static function extension(string $fileName): string
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    }
}
