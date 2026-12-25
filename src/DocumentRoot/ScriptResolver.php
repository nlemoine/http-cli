<?php

declare(strict_types=1);

namespace n5s\HttpCli\DocumentRoot;

use InvalidArgumentException;
use n5s\HttpCli\Exception\ScriptNotFoundException;
use n5s\HttpCli\Exception\ScriptNotReadableException;
use RuntimeException;

/**
 * Finds the script a request runs. It is always a file inside the document root, symbolic links resolved.
 *
 * @internal
 */
final readonly class ScriptResolver
{
    private string $documentRoot;

    /**
     * @param string|null $frontController A path relative to the document root, or an absolute one inside it
     */
    public function __construct(
        string $documentRoot,
        private ?string $frontController,
    ) {
        if ($documentRoot === '') {
            throw new InvalidArgumentException('The document root must not be empty.');
        }

        $this->documentRoot = rtrim($documentRoot, '/\\');
    }

    /**
     * Find the script a request path names.
     *
     * The path is decoded once, then normalized ("." and ".." segments, repeated separators), as a web server does.
     * Every check is made on the result.
     *
     * @param string $path Path of the request URL, still percent-encoded
     * @return Script|null Null when the path names no script: a static file or the front controller answers
     * @throws ScriptNotFoundException
     * @throws ScriptNotReadableException
     */
    public function resolvePath(string $path): ?Script
    {
        $documentRootRealPath = $this->resolveDocumentRoot();
        $path = self::normalizeSeparators(rawurldecode($path));
        $segments = str_contains($path, "\0") ? null : PathSegments::normalize($path);

        if ($segments === null) {
            // Above the document root, or not a path
            throw new ScriptNotFoundException($path);
        }

        $isDirectory = preg_match('#(^|/)\.{0,2}$#D', $path) === 1;

        foreach ($segments as $index => $segment) {
            if (! str_ends_with($segment, '.php')) {
                continue;
            }

            $script = array_slice($segments, 0, $index + 1);
            $rest = array_slice($segments, $index + 1);

            if ($isDirectory) {
                $rest[] = '';
            }

            if ($rest !== [] && is_dir($this->documentRoot . '/' . implode('/', $script))) {
                continue;
            }

            return $this->resolveScript($documentRootRealPath, $script, implode('/', ['', ...$rest]));
        }

        // The front controller, whatever its name, is the index of the document root itself
        if ($isDirectory && ($segments !== [] || $this->frontController === null)) {
            $segments[] = 'index.php';

            if (is_file($this->documentRoot . '/' . implode('/', $segments))) {
                return $this->resolveScript($documentRootRealPath, $segments);
            }
        }

        return null;
    }

    /**
     * @throws ScriptNotFoundException
     * @throws ScriptNotReadableException
     */
    public function resolveFrontController(): Script
    {
        if ($this->frontController === null) {
            // A path that names nothing is then a missing file, as for a web server
            throw new ScriptNotFoundException('');
        }

        $documentRootRealPath = $this->resolveDocumentRoot();
        $file = self::normalizeSeparators($this->frontController);

        if (str_starts_with($file, '/') || preg_match('#^[A-Za-z]:/#', $file) === 1) {
            $file = $this->relativePath($file, $documentRootRealPath);
        }

        $segments = $file === null || str_contains($file, "\0") ? null : PathSegments::normalize($file);

        if ($segments === null) {
            throw new ScriptNotFoundException($this->frontController);
        }

        return $this->resolveScript($documentRootRealPath, $segments);
    }

    /**
     * @param list<string> $segments Path relative to the document root
     */
    private function resolveScript(string $documentRootRealPath, array $segments, string $pathInfo = ''): Script
    {
        $scriptName = '/' . implode('/', $segments);
        $realPath = RealPath::resolve($this->documentRoot . $scriptName);

        if (
            $realPath === false
            || ! is_file($realPath)
            || ! str_starts_with($realPath, rtrim($documentRootRealPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        ) {
            throw new ScriptNotFoundException($scriptName);
        }

        if (! is_readable($realPath)) {
            throw new ScriptNotReadableException($scriptName);
        }

        return new Script($realPath, $scriptName, $pathInfo);
    }

    /**
     * @return string|null The path relative to the document root, or null when it doesn't start with it
     */
    private function relativePath(string $file, string $documentRootRealPath): ?string
    {
        foreach ([$this->documentRoot, $documentRootRealPath] as $prefix) {
            $prefix = rtrim(self::normalizeSeparators($prefix), '/') . '/';

            if (str_starts_with($file, $prefix)) {
                return substr($file, strlen($prefix));
            }
        }

        return null;
    }

    /**
     * Resolve the document root. Everything a request leads to is looked up after this call.
     *
     * @throws RuntimeException When it isn't a directory
     */
    public function resolveDocumentRoot(): string
    {
        // realpath() answers from a cache that PHP keeps for realpath_cache_ttl seconds. A directory replaced by a
        // symbolic link since the last request would still look like a directory: the path would be checked as it
        // was, then opened as it is.
        clearstatcache(true);

        // The separator is the one removed in the constructor: without it, the root of the filesystem would be an empty
        // path, which is the working directory for realpath()
        $documentRootRealPath = RealPath::resolve($this->documentRoot . '/');

        if ($documentRootRealPath === false || ! is_dir($documentRootRealPath)) {
            throw new RuntimeException(sprintf('The document root "%s" does not exist or is not a directory.', $this->documentRoot));
        }

        return $documentRootRealPath;
    }

    private static function normalizeSeparators(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }
}
