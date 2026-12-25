<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server\Process;

use n5s\HttpCli\Server\Process\ServerProcess;
use n5s\HttpCli\Server\Process\TemporaryDirectory;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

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

    /**
     * Its objects are destroyed too. What the process has written would be lost, the port of the built-in server for
     * example.
     */
    #[RequiresPhpExtension('pcntl')]
    public function testACopyOfTheCallerTakesNoOutput(): void
    {
        $directory = new TemporaryDirectory(sys_get_temp_dir() . '/http-cli-test-' . bin2hex(random_bytes(8)));
        $directory->create();

        try {
            $code = <<<'PHP'
                require $argv[1];
                $written = $argv[2] . '/written';
                $process = new n5s\HttpCli\Server\Process\ServerProcess(['sh', '-c', 'echo written >&2; touch "$0"; exec sleep 20', $written], $argv[2], [], new n5s\HttpCli\Server\Process\TemporaryDirectory($argv[2] . '/process'));
                $process->start();
                for ($i = 0; $i < 1000 && ! is_file($written); $i++) {
                    usleep(10_000);
                    clearstatcache();
                }
                $id = pcntl_fork();
                if ($id === 0) {
                    exit;
                }
                pcntl_waitpid($id, $status);
                echo $process->isRunning() ? 'running ' : 'ended ', $process->getErrorOutput();
                $process->stop();
                PHP;
            $caller = new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php', $directory->path]);

            $this->assertSame("running written\n", $caller->mustRun()->getOutput());
        } finally {
            $directory->remove();
        }
    }

    /**
     * The system can refuse the second process of the shell, and not the first one: nobody would watch it.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresFunction('posix_setrlimit')]
    public function testNothingIsLeftWhenTheUserHasTooManyProcesses(): void
    {
        $directory = new TemporaryDirectory(sys_get_temp_dir() . '/http-cli-test-' . bin2hex(random_bytes(8)));
        $directory->create();
        $path = $directory->getPath('ids');
        touch($path);
        $code = <<<'PHP'
            require $argv[1];
            // It counts the threads. The other programs of the user can start and end some meanwhile.
            $threads = array_filter(glob('/proc/[0-9]*/task/*'), static fn (string $directory): bool => @fileowner($directory) === posix_getuid());
            $limit = count($threads) + (int) $argv[4];
            posix_setrlimit(POSIX_RLIMIT_NPROC, $limit, $limit);
            $process = new n5s\HttpCli\Server\Process\ServerProcess(['sh', '-c', 'echo $$ >> "$0"; exec sleep 20', $argv[3]], $argv[2], [], new n5s\HttpCli\Server\Process\TemporaryDirectory($argv[2] . '/process' . $argv[4]), isWatched: true);
            try {
                $process->start();
                for ($end = microtime(true) + 0.3; $process->isRunning() && microtime(true) < $end;) {
                    usleep(1000);
                }
            } catch (n5s\HttpCli\Exception\ConnectException) {
            }
            echo $process->isRunning() ? 'running' : 'ended';
            $process->stop();
            PHP;

        try {
            // One more process each time, until there are enough of them
            for ($i = 0, $output = ''; $i < 100 && $output !== 'running'; $i++) {
                $output = (new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php', $directory->path, $path, (string) $i]))->mustRun()->getOutput();
            }

            usleep(200_000);
            $ids = array_map(intval(...), file($path, FILE_IGNORE_NEW_LINES) ?: []);
            $leftIds = array_filter($ids, static fn (int $id): bool => posix_kill($id, 0));
            array_map(static fn (int $id): bool => posix_kill($id, 9), $leftIds);

            $this->assertSame('running', $output);
            $this->assertNotSame([], $ids);
            $this->assertSame([], $leftIds);
        } finally {
            $directory->remove();
        }
    }
}
