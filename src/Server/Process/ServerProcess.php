<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server\Process;

use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * A process of PHP that listens, with its private directory and what it writes to the error output. The directory exists
 * as long as the process does.
 *
 * @internal
 */
final class ServerProcess
{
    /**
     * Bytes kept of what a script writes to the error output: the last ones
     */
    private const int MAX_ERROR_OUTPUT_SIZE = 1024 * 1024;

    /**
     * Where PHP listens, in the directory, when it is not on a port
     */
    public const string SOCKET_FILE = 's';

    /**
     * The one that proc_open() and exec() run too
     */
    private const string SHELL = '/bin/sh';

    /**
     * Seconds left to the process to end after SIGTERM, before SIGKILL
     */
    private const float STOP_TIMEOUT = 0.3;

    /**
     * Runs the command given as arguments, and kills it at SIGTERM or once the standard input is closed. The system closes
     * it when the current process dies, whatever kills it, unless a copy made with pcntl_fork() keeps it open. The command
     * doesn't get this input, that zsh would give to it.
     *
     * It also kills the command when the shell has to end: the system can refuse its second process, and nobody would watch
     * the first one. The message that tells it is kept, the other ones of the shell are not.
     *
     * It waits for the end of both processes: in a container without an init process, nobody else would, and each request
     * would leave a zombie. The signal can come before it knows the ID: "kill" fails then, and "wait" alone would wait for
     * a process that nobody stops. The variable has a name that the environment doesn't have, it would give another ID. The
     * signal can also come once the command has ended by itself: it would interrupt the last "wait".
     */
    private const string WATCHDOG = 'trap \'{ kill -9 $http_cli_pid && wait $http_cli_pid; } 2>/dev/null\' TERM; trap \'kill -9 $http_cli_pid 2>/dev/null\' EXIT; exec 3<&0; "$@" </dev/null & http_cli_pid=$!; (read -r line <&3; kill -9 $http_cli_pid) 2>/dev/null & w=$!; exec 2>/dev/null; wait $http_cli_pid; s=$?; trap \'\' TERM; trap - EXIT; kill -9 $w; wait $w; exit $s';

    private readonly Process $process;

    /**
     * ID of the process that has started this one, null before. A copy of it, made with pcntl_fork(), has this object too.
     */
    private int|false|null $callerId = null;

    /**
     * Standard input of the watchdog
     */
    private readonly ?InputStream $input;

    private string $errorOutput = '';

    private bool $hasOutput = false;

    /**
     * @param list<string> $command
     * @param array<string, string|false> $env
     * @param bool $isWatched Whether a shell kills the process when the current one dies, and at once when it is stopped.
     *                        Windows has none.
     */
    public function __construct(
        private readonly array $command,
        private readonly string $workingDirectory,
        array $env,
        public readonly TemporaryDirectory $directory,
        bool $isWatched = false,
    ) {
        $this->input = $isWatched ? new InputStream() : null;
        // The shell gets the command as arguments: it reads nothing in them
        $command = $isWatched ? [self::SHELL, '-c', self::WATCHDOG, 'sh', ...$command] : $command;
        $this->process = new class($command, $workingDirectory, $env, $this->input, self::getCallerId()) extends Process {
            /**
             * @param list<string> $command
             * @param array<string, string|false> $env
             */
            public function __construct(
                array $command,
                string $workingDirectory,
                array $env,
                ?InputStream $input,
                private readonly int|false $callerId,
            ) {
                parent::__construct($command, $workingDirectory, $env, $input, null);
            }

            /**
             * It reads the output a last time. In a copy of the current process, it would take it from the original.
             */
            public function __destruct()
            {
                if ($this->callerId === ServerProcess::getCallerId()) {
                    parent::__destruct();
                }
            }
        };
        // The process would keep everything
        $this->process->disableOutput();
    }

    /**
     * @throws TransportException When the directory can't be created, or PHP can't be started. stop() removes what is left.
     */
    public function start(): void
    {
        $this->callerId = self::getCallerId();
        $this->directory->create();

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

    /**
     * It reads the output of the process too: PHP waits when nobody does. A copy of the current process gets false, and
     * leaves the output to the original.
     */
    public function isRunning(): bool
    {
        $this->hasOutput = false;

        return $this->callerId === self::getCallerId() && $this->process->isRunning();
    }

    /**
     * Whether the last call of isRunning() has read something. There can be more.
     */
    public function hasOutput(): bool
    {
        return $this->hasOutput;
    }

    /**
     * @return int|null 128 and the number of the signal when one has ended the process. Null while it runs, in a copy of the
     *                  current process, and when the current process has waited for all its children itself.
     */
    public function getExitCode(): ?int
    {
        $exitCode = $this->callerId === self::getCallerId() ? $this->process->getExitCode() : null;

        return $exitCode === -1 ? null : $exitCode;
    }

    public function getErrorOutput(): string
    {
        return $this->errorOutput;
    }

    /**
     * Whether both have the same command, but for the name of their directory, and start in the same place.
     */
    public function isSameAs(self $process): bool
    {
        // Not their path: the command can hold it with other characters, escaped for PHP
        $names = [basename($this->directory->path), basename($process->directory->path)];

        return $this->workingDirectory === $process->workingDirectory
            && str_replace($names, '', $this->command) === str_replace($names, '', $process->command);
    }

    /**
     * Forget the last request: its files, and what was written to the error output until now.
     */
    public function clear(): void
    {
        $this->directory->clear(self::SOCKET_FILE);
        $this->errorOutput = '';
    }

    /**
     * Stop the process and remove its directory. It does nothing in a copy of the current process.
     */
    public function stop(): void
    {
        if ($this->callerId !== self::getCallerId()) {
            return;
        }

        // The signal can come before the shell knows which process to kill
        $this->input?->close();
        $this->process->stop(self::STOP_TIMEOUT);
        $this->directory->remove();
    }

    /**
     * Whether a shell can watch PHP. The smallest containers have none.
     */
    public static function hasShell(): bool
    {
        // Silenced: open_basedir can forbid to look there
        return DIRECTORY_SEPARATOR === '/' && @is_executable(self::SHELL);
    }

    /**
     * ID of the process that runs this code: the one that starts the processes of PHP, or a copy of it.
     */
    public static function getCallerId(): int|false
    {
        // Some hosts disable it
        return function_exists('getmypid') ? getmypid() : false;
    }
}
