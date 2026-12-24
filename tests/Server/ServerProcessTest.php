<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\Server\ServerProcess;
use n5s\HttpCli\Server\TemporaryDirectory;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class ServerProcessTest extends TestCase
{
    /**
     * The shell that watches the process can get the signal before it knows which process to kill. It is a matter of
     * microseconds, so this needs many tries.
     */
    #[RequiresPhpExtension('posix')]
    public function testStopsAtAnyMomentOfTheStart(): void
    {
        $directory = new TemporaryDirectory(sys_get_temp_dir() . '/http-cli-test-' . bin2hex(random_bytes(8)));
        $directory->create();
        $path = $directory->getPath('ids');
        touch($path);

        try {
            for ($i = 0; $i < 300; $i++) {
                $process = new ServerProcess(['sh', '-c', 'echo $$ >> "$0"; exec sleep 20', $path], $directory->path, [], new TemporaryDirectory($directory->getPath('process')), isWatched: true);
                $process->start();
                usleep($i * 30);
                $process->stop();
            }

            // The time to write its ID, for one that was left
            usleep(200_000);
            $ids = array_map(intval(...), file($path, FILE_IGNORE_NEW_LINES) ?: []);
            $leftIds = array_filter($ids, static fn (int $id): bool => posix_kill($id, 0));
            array_map(static fn (int $id): bool => posix_kill($id, 9), $leftIds);

            $this->assertNotSame([], $ids);
            $this->assertSame([], $leftIds);
        } finally {
            $directory->remove();
        }
    }
}
