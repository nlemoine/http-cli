<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use PHPUnit\Framework\TestCase;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Process\Process;

/**
 * Abstract base class for HTTP CLI Client tests that need temporary file fixtures.
 *
 * Provides common setup/teardown for temporary directories and helper methods
 * for creating test files.
 */
abstract class AbstractHttpCliTestCase extends TestCase
{
    /**
     * Writes the ID of the process and its directory of uploads next to the document root, for the checks made once the
     * request is over. The second file is complete as soon as it exists: PHP can be stopped at any time after that.
     */
    protected const string REMEMBER = 'file_put_contents(dirname(__DIR__) . "/pid", getmypid()); file_put_contents(dirname(__DIR__) . "/directory.tmp", ini_get("upload_tmp_dir")); rename(dirname(__DIR__) . "/directory.tmp", dirname(__DIR__) . "/directory");';

    /**
     * Spatie temporary directory instance.
     */
    protected TemporaryDirectory $temporaryDirectory;

    /**
     * Temporary directory root path for test fixtures.
     */
    protected string $tempDir;

    /**
     * Document root directory for PHP test files.
     */
    protected string $testDocumentRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryDirectory = (new TemporaryDirectory())
            ->name('http-cli-test-' . uniqid())
            ->create();

        $this->tempDir = $this->temporaryDirectory->path();
        $this->testDocumentRoot = $this->temporaryDirectory->path('public');

        if (! is_dir($this->testDocumentRoot)) {
            mkdir($this->testDocumentRoot, 0755, true);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->temporaryDirectory->delete();
    }

    /**
     * Create a PHP test file in the document root.
     *
     * @param string $name File name without .php extension
     * @param string $content PHP content to write
     * @return string Full path to the created file
     */
    protected function createTestFile(string $name, string $content): string
    {
        $filePath = $this->testDocumentRoot . '/' . $name . '.php';
        file_put_contents($filePath, $content);

        return $filePath;
    }

    /**
     * Create a subdirectory in the document root.
     *
     * @param string $path Relative path from document root
     * @return string Full path to the created directory
     */
    protected function createDirectory(string $path): string
    {
        $fullPath = $this->testDocumentRoot . '/' . ltrim($path, '/');
        if (! is_dir($fullPath)) {
            mkdir($fullPath, 0755, true);
        }

        return $fullPath;
    }

    /**
     * Replace a file or a directory with a symbolic link, as another program would while the client lives.
     *
     * Done in another process on purpose: rename() and unlink() empty the realpath cache of the process that calls
     * them, and the tests that use this are about what the client does when nothing emptied it.
     */
    protected function replaceWithSymlinkInAnotherProcess(string $path, string $target): void
    {
        (new Process([PHP_BINARY, '-r', 'rename($argv[1], $argv[1] . ".replaced"); symlink($argv[2], $argv[1]);', $path, $target]))->mustRun();
    }

    /**
     * Path of a PHP binary that runs the real one with the given ini options,
     * to pass as the client's phpExecutable. What the script sees must not
     * depend on the php.ini of the machine running the tests.
     */
    protected function phpWithIni(string $iniOptions): string
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('The PHP wrapper is a shell script');
        }

        $wrapper = $this->tempDir . '/php-' . md5($iniOptions);
        file_put_contents($wrapper, sprintf("#!/bin/sh\nexec %s %s \"\$@\"\n", escapeshellarg(PHP_BINARY), $iniOptions));
        chmod($wrapper, 0755);

        return $wrapper;
    }

    /**
     * Seconds of processor that this process has used, without its children
     */
    protected static function getCpuTime(): float
    {
        $usage = getrusage() ?: [];

        return ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_sec'] ?? 0) + (($usage['ru_utime.tv_usec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0)) / 1e6;
    }

    /**
     * Neither the process of the script nor the files of its request.
     */
    protected function assertNothingIsLeft(): void
    {
        $processId = (int) file_get_contents($this->tempDir . '/pid');
        $directory = (string) file_get_contents($this->tempDir . '/directory');
        $this->assertGreaterThan(0, $processId);
        $this->assertNotSame('', $directory);
        $this->assertDirectoryDoesNotExist($directory);

        if (DIRECTORY_SEPARATOR === '\\') {
            exec(sprintf('tasklist /FI "PID eq %d" /FO CSV /NH', $processId), $output);
        } else {
            exec(sprintf('ps -o pid= -p %d', $processId), $output);
        }

        $this->assertStringNotContainsString((string) $processId, implode('', $output));
    }
}
