<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use n5s\HttpCli\Exception\ConnectException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * A process of PHP that listens, with its private directory and what it writes to the error output.
 *
 * @internal
 */
final class ServerProcess
{
    /**
     * Bytes kept of what a script writes to the error output: the last ones
     */
    public const int MAX_ERROR_OUTPUT_SIZE = 1024 * 1024;

    /**
     * Seconds left to the process to end after SIGTERM, before SIGKILL
     */
    private const float STOP_TIMEOUT = 0.3;

    private readonly Process $process;

    private string $errorOutput = '';

    private bool $hasOutput = false;

    /**
     * @param list<string> $command
     * @param array<string, string|false> $env
     */
    public function __construct(
        array $command,
        string $workingDirectory,
        array $env,
        public readonly TemporaryDirectory $directory,
    ) {
        $this->process = new Process($command, $workingDirectory, $env, timeout: null);
        // The process would keep everything
        $this->process->disableOutput();
    }

    /**
     * @throws ConnectException
     */
    public function start(): void
    {
        // Without this object, that the process would keep alive
        $errorOutput = &$this->errorOutput;
        $hasOutput = &$this->hasOutput;

        try {
            $this->process->start(static function (string $type, string $data) use (&$errorOutput, &$hasOutput): void {
                $hasOutput = true;

                if ($type === Process::ERR) {
                    $errorOutput = substr($errorOutput . $data, -self::MAX_ERROR_OUTPUT_SIZE);
                }
            });
        } catch (ExceptionInterface $e) {
            throw new ConnectException('Could not start PHP: ' . $e->getMessage(), 0, $e);
        }
    }

    public function isStarted(): bool
    {
        return $this->process->isStarted();
    }

    /**
     * It reads the output of the process too: PHP waits when nobody does.
     */
    public function isRunning(): bool
    {
        $this->hasOutput = false;

        return $this->process->isRunning();
    }

    /**
     * Whether the last call of isRunning() has read something. There can be more.
     */
    public function hasOutput(): bool
    {
        return $this->hasOutput;
    }

    public function getErrorOutput(): string
    {
        return $this->errorOutput;
    }

    public function stop(): void
    {
        $this->process->stop(self::STOP_TIMEOUT);
    }
}
