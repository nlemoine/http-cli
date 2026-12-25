<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server\Process;

use n5s\HttpCli\Server\Process\IdleProcessPool;
use n5s\HttpCli\Server\Process\ServerProcess;
use n5s\HttpCli\Server\Process\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

/**
 * With another program than PHP, that starts at once. See also PhpCgiServerMaxRequestsTest.
 */
final class IdleProcessPoolTest extends TestCase
{
    /**
     * @var list<ServerProcess>
     */
    private array $processes = [];

    protected function setUp(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('No server keeps its processes there');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }
    }

    public function testGivesTheLastProcessThatWasStartedInTheSameWay(): void
    {
        $pool = new IdleProcessPool();
        $first = $this->startProcess('30');
        $second = $this->startProcess('30');
        $other = $this->startProcess('31');

        foreach ([$first, $second, $other] as $process) {
            $pool->add($process);
        }

        // The oldest ones are the first to be stopped: they are only used when there is nothing else
        $this->assertSame($second, $pool->take($this->createProcess('30')));
        $this->assertSame($first, $pool->take($this->createProcess('30')));
        $this->assertNull($pool->take($this->createProcess('30')));
        $this->assertSame($other, $pool->take($this->createProcess('31')));
    }

    public function testStopsTheProcessesThatHaveWaitedTheMost(): void
    {
        $pool = new IdleProcessPool();
        [$first, $second, $third] = $processes = [$this->startProcess('30'), $this->startProcess('30'), $this->startProcess('30')];

        foreach ($processes as $process) {
            $pool->add($process);
        }

        $pool->reduce(3);
        $this->assertTrue($first->isRunning());
        $pool->reduce(1);
        $this->assertSame([false, false, true], [$first->isRunning(), $second->isRunning(), $third->isRunning()]);
        $this->assertDirectoryDoesNotExist($first->directory->path);

        // More requests than the limit can run, with the ones of the callbacks
        $pool->reduce(-1);
        $this->assertFalse($third->isRunning());
        $this->assertNull($pool->take($this->createProcess('30')));
    }

    private function startProcess(string $seconds): ServerProcess
    {
        $this->processes[] = $process = $this->createProcess($seconds);
        $process->start();

        return $process;
    }

    private function createProcess(string $seconds): ServerProcess
    {
        return new ServerProcess(['sleep', $seconds], sys_get_temp_dir(), [], new TemporaryDirectory(sys_get_temp_dir() . '/n5s-test-' . bin2hex(random_bytes(4))), isWatched: true);
    }
}
