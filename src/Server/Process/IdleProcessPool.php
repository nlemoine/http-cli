<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server\Process;

/**
 * The processes of PHP that have ended a request and wait for another one.
 *
 * @internal
 */
final class IdleProcessPool
{
    /**
     * @var array<int, ServerProcess> The last one is the one that has waited the least
     */
    private array $processes = [];

    public function add(ServerProcess $process): void
    {
        // Nothing of the request stays on the disk meanwhile
        $process->clear();
        $this->processes[] = $process;
    }

    /**
     * @param ServerProcess $newProcess The one to start when there is none
     * @return ServerProcess|null One that was started in the same way, null when there is none
     */
    public function take(ServerProcess $newProcess): ?ServerProcess
    {
        foreach (array_reverse($this->processes, true) as $key => $process) {
            if (! $process->isSameAs($newProcess)) {
                continue;
            }

            unset($this->processes[$key]);

            if ($process->isRunning()) {
                // A program that the last script has left can write at any time
                $process->clear();

                return $process;
            }

            $process->stop();
        }

        return null;
    }

    /**
     * Stop the ones that have waited the most, when there are more of them than a number. The ones that have ended don't
     * count: only what is left of them is removed.
     */
    public function reduce(int $count): void
    {
        foreach ($this->processes as $key => $process) {
            if (! $process->isRunning()) {
                $process->stop();
                unset($this->processes[$key]);
            }
        }

        while ($this->processes !== [] && count($this->processes) > $count) {
            array_shift($this->processes)->stop();
        }
    }
}
