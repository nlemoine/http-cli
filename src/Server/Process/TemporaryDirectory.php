<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server\Process;

use FilesystemIterator;
use n5s\HttpCli\Exception\ConnectException;
use UnexpectedValueException;

/**
 * A directory that only the current user can read, with the files that PHP needs or makes.
 *
 * Not with symfony/filesystem, which would be one more dependency for this only.
 *
 * @internal
 */
final readonly class TemporaryDirectory
{
    public function __construct(
        public string $path,
    ) {
    }

    /**
     * @return string Path of a file or a directory in this one
     */
    public function getPath(string $name): string
    {
        return $this->path . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * @throws ConnectException PHP needs it to start
     */
    public function create(): void
    {
        if (! @mkdir($this->path, 0700)) {
            throw new ConnectException(sprintf('Could not create the directory "%s".', $this->path));
        }
    }

    /**
     * @throws ConnectException PHP needs the file before the request
     */
    public function write(string $name, string $contents): void
    {
        $file = $this->getPath($name);

        if (@file_put_contents($file, $contents) !== strlen($contents)) {
            throw new ConnectException(sprintf('Could not write the file "%s".', $file));
        }
    }

    /**
     * Remove everything it holds but one file.
     */
    public function clear(string $keptName): void
    {
        self::removeContents($this->path, $this->getPath($keptName));
    }

    /**
     * Remove it with everything it holds. It does nothing when it doesn't exist: the script can remove files too.
     */
    public function remove(): void
    {
        self::removeDirectory($this->path);
    }

    private static function removeDirectory(string $directory): void
    {
        self::removeContents($directory);
        @rmdir($directory);
    }

    private static function removeContents(string $directory, ?string $keptPath = null): void
    {
        try {
            // It never gives the parent directory. Read at once: removing a file while reading could skip others.
            $paths = array_keys(iterator_to_array(new FilesystemIterator($directory)));
        } catch (UnexpectedValueException) {
            return;
        }

        foreach ($paths as $path) {
            if ($path === $keptPath) {
                continue;
            }

            if (is_dir($path) && ! is_link($path)) {
                self::removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
    }
}
