<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server\Process;

use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Server\Process\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Nothing was sent when it fails: the request can be sent again.
 */
final class TemporaryDirectoryTest extends TestCase
{
    public function testADirectoryThatCanNotBeCreated(): void
    {
        // It is there already
        $path = (string) realpath(sys_get_temp_dir());

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Could not create the directory "' . $path . '".');

        (new TemporaryDirectory($path))->create();
    }

    public function testAFileThatCanNotBeWritten(): void
    {
        $directory = new TemporaryDirectory(sys_get_temp_dir() . '/http-cli-test-' . bin2hex(random_bytes(8)));

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Could not write the file "' . $directory->getPath('name') . '".');

        $directory->write('name', 'contents');
    }
}
