<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use FilesystemIterator;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use stdClass;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;
use UnexpectedValueException;
use WeakReference;

/**
 * Runs each script with its own `php -S`, which listens on a port of 127.0.0.1 and ends after one request.
 *
 * Nothing is left when the current process ends, even with a fatal error. Only a signal that kills it leaves the servers
 * that have not received their request yet, and the private directory.
 *
 * @internal
 */
final class BuiltInServer implements ServerInterface
{
    /**
     * Seconds left to the process to end after SIGTERM, before SIGKILL
     */
    private const float STOP_TIMEOUT = 0.3;

    /**
     * Seconds left to the server to end by itself once the response is sent. It does unless the host disables
     * posix_kill().
     */
    private const float EXIT_TIMEOUT = 0.05;

    /**
     * Seconds left to a server that closes the connection to say it in its log, or to die
     */
    private const float CLOSE_TIMEOUT = 1.0;

    private const string ADDRESS = '127\.0\.0\.1:\d+';

    /**
     * @var array<int, array{connection: Connection, process: Process, secret: string, directory: string, session: array{array<mixed>, string}|null}>
     *      Requests that are not over, by ID of their connection. A session is the given array and its serialized form.
     */
    private array $requests = [];

    /**
     * What this object keeps on the disk: the sessions of PHP, and a directory for each request that is not over
     */
    private ?string $directory = null;

    private readonly int|false $processId;

    private bool $hasOutput = false;

    /**
     * @param list<string> $phpOptions Arguments for the PHP binary, they win over the ones set here. Not -q: the script
     *                                 would send no headers.
     * @param array<string, string|false> $environment Environment variables of PHP, on top of the ones of the current
     *                                                 process. False removes one.
     */
    public function __construct(
        private readonly string $documentRoot,
        private readonly string $phpExecutable,
        private readonly array $phpOptions = [],
        private readonly array $environment = [],
    ) {
        $this->processId = self::getProcessId();
    }

    public function __destruct()
    {
        $this->shutdown();
    }

    public function start(Request $request, Script $script, array $serverParams, TransferOptions $options = new TransferOptions()): Connection
    {
        $secret = bin2hex(random_bytes(16));
        $connection = new Connection($request, $secret, $options);
        $session = $options->session === null ? null : [$options->session, serialize($options->session)];
        $directory = $this->getDirectory() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8));

        self::createDirectory($directory);

        try {
            // The other users of the machine can read a command line, and Windows limits the size of the environment
            self::writeFile(self::getContextFile($directory), serialize([
                'secret' => $secret,
                'script' => $script->realPath,
                'server' => $serverParams,
                'session' => $session === null ? null : self::getSessionFile($directory),
            ]));

            if ($session !== null) {
                self::writeFile(self::getSessionFile($directory), $session[1]);
            }

            $process = new Process($this->getCommand($directory), $this->documentRoot, [
                // The server would start that many processes
                'PHP_CLI_SERVER_WORKERS' => false,
            ] + $this->environment, timeout: null);
            $process->start(function (): void {
                $this->hasOutput = true;
            });
        } catch (Throwable $e) {
            self::removeDirectory($directory);

            throw $e instanceof ExceptionInterface ? new TransportException('Could not start PHP: ' . $e->getMessage(), 0, $e) : $e;
        }

        $this->requests[spl_object_id($connection)] = [
            'connection' => $connection,
            'process' => $process,
            'secret' => $secret,
            'directory' => $directory,
            'session' => $session,
        ];

        return $connection;
    }

    public function select(float $timeout): void
    {
        $this->hasOutput = false;
        $read = $write = [];
        // A pipe can't be waited for on every system. A shorter wait lets PHP go on when it has filled it.
        $isBusy = false;

        foreach ($this->requests as $id => ['connection' => $connection]) {
            // Its callback is sending another request: this one goes on when it returns
            if ($connection->isInCallback()) {
                continue;
            }

            $this->update($id);
            $socket = $connection->getSocket();

            if ($socket === null || $connection->isEnded()) {
                $isBusy = $isBusy || ! $connection->isClosed();

                continue;
            }

            $read[$id] = $socket;

            if ($connection->isSending()) {
                $write[$id] = $socket;
            }
        }

        $wait = (int) (1e6 * min(max($timeout, 0.0), $isBusy || $this->hasOutput ? 0.001 : 0.01));

        if ($read === []) {
            if ($this->requests !== []) {
                usleep($wait);
            }

            return;
        }

        $except = null;

        // Silenced: a signal received by the current process interrupts it
        @stream_select($read, $write, $except, 0, $wait);
    }

    public function stop(Connection $connection): void
    {
        $this->close(spl_object_id($connection), new TransportException('The request was canceled.'));
    }

    private function update(int $id): void
    {
        // A callback of another request may have ended this one
        if (! isset($this->requests[$id])) {
            return;
        }

        try {
            $this->transfer($id, $this->requests[$id]['connection'], $this->requests[$id]['process']);
        } catch (Throwable $e) {
            $this->close($id, $e);
        }
    }

    /**
     * Connect once PHP listens, send and receive what can be, end once the response is there or a limit is reached.
     */
    private function transfer(int $id, Connection $connection, Process $process): void
    {
        // Reads the output of the process too: PHP waits when nobody does
        $isRunning = $process->isRunning();

        if ($connection->getSocket() === null) {
            // PHP writes this line before any code of the script runs
            if ($isRunning && preg_match('#\(http://127\.0\.0\.1:(\d+)\) started#', $process->getErrorOutput(), $matches) === 1) {
                $connection->open((int) $matches[1]);
            } elseif (! $isRunning) {
                throw new TransportException('PHP ended before it could receive the request: ' . trim($this->getErrorOutput($id, false)));
            }
        }

        $connection->write();
        // Before the state of the process and the limits: the response may have arrived long ago, if the caller was busy
        $connection->read();

        // A callback has given up the request
        if ($connection->isClosed()) {
            return;
        }

        // Another program can keep the connection of a process that died open
        if ($connection->isEnded() || (! $isRunning && $connection->getIdleTime() > 0.1)) {
            $this->end($id, $connection, $process);

            return;
        }

        $connection->checkTimeout();
    }

    /**
     * End a request whose server has closed the connection, once it is known whether the server did it on purpose.
     */
    private function end(int $id, Connection $connection, Process $process): void
    {
        // The server writes it just before it closes the connection, when the response is sent and the script has ended.
        // An exit code would not tell more: on Windows, there is none but the one of a process that was stopped.
        $isComplete = str_contains($process->getErrorOutput(), $connection->getLocalAddress() . ' Closing');

        if ($process->isRunning()) {
            $timeout = match (true) {
                ! $isComplete => self::CLOSE_TIMEOUT,
                // There is no posix_kill() there
                DIRECTORY_SEPARATOR === '\\' => 0.0,
                default => self::EXIT_TIMEOUT,
            };

            if ($connection->getIdleTime() < $timeout) {
                return;
            }
        }

        if ($isComplete) {
            // An error of the server itself, which may close the connection without reading the whole body. Windows then
            // drops what it has received: the page of the error, or the whole response.
            $isServerError = preg_match('#' . preg_quote($connection->getLocalAddress(), '#') . ' \[(\d{3})]: #', $process->getErrorOutput(), $matches) === 1;

            if (! $connection->isStarted()) {
                if (! $isServerError) {
                    throw new TransportException('PHP refused the request: ' . trim($this->getErrorOutput($id, false)));
                }

                $connection->receive(sprintf("HTTP/1.1 %d\r\n\r\n", $matches[1]));
            }

            $connection->finish($isServerError);
            $this->close($id);

            return;
        }

        if ($connection->isStarted()) {
            throw new TransportException('PHP ended in the middle of the response.');
        }

        // As a web server does when the process of the script dies
        $connection->receive("HTTP/1.1 500 Internal Server Error\r\n\r\n");
        $this->close($id);
    }

    /**
     * Stop the process of a request, remove its files and give the result to its connection.
     */
    private function close(int $id, ?Throwable $exception = null): void
    {
        if (! isset($this->requests[$id])) {
            return;
        }

        ['connection' => $connection, 'process' => $process, 'directory' => $directory] = $this->requests[$id];
        $process->stop(self::STOP_TIMEOUT);
        $errorOutput = $this->getErrorOutput($id, true);
        $session = null;

        if ($exception === null) {
            try {
                $session = $this->readSession($id);
            } catch (TransportException $e) {
                $exception = $e;
            }
        }

        unset($this->requests[$id]);
        self::removeDirectory($directory);
        $connection->close($errorOutput, $session, $exception);
    }

    /**
     * @return array<mixed>|null
     */
    private function readSession(int $id): ?array
    {
        ['session' => $session, 'directory' => $directory] = $this->requests[$id];

        if ($session === null) {
            return null;
        }

        [$given, $serialized] = $session;
        $data = (string) @file_get_contents(self::getSessionFile($directory));

        if ($data === $serialized) {
            return $given;
        }

        // The script can write anything there
        $data = @unserialize($data, [
            'allowed_classes' => [stdClass::class],
        ]);

        if (! is_array($data)) {
            throw new TransportException('PHP gave no valid session back.');
        }

        return $data;
    }

    /**
     * @param bool $isFiltered Without what the server writes to its own log
     */
    private function getErrorOutput(int $id, bool $isFiltered): string
    {
        $output = $this->requests[$id]['process']->getErrorOutput();

        if ($isFiltered) {
            $output = (string) preg_replace(
                '#\[[^]\r\n]{1,40}] (?:PHP \S+ Development Server \(\S+\) started|' . self::ADDRESS . ' (?:Accepted|Closing|Invalid request .*|\[\d+]: .*))\R#',
                '',
                $output
            );
        }

        return str_replace($this->requests[$id]['secret'], '', $output);
    }

    /**
     * @return list<string>
     */
    private function getCommand(string $directory): array
    {
        $sessionPath = $this->getDirectory() . DIRECTORY_SEPARATOR . 'sessions';
        // PHP looks for a depth and a mode before the first ones, these are the default values
        $sessionPath = str_contains($sessionPath, ';') ? '0;600;' . $sessionPath : $sessionPath;
        $options = [
            'n5s_http_cli.context=' . self::quote(self::getContextFile($directory)),
            // It costs more than it saves for a single request
            'opcache.enable=0',
            // PHP answers with a 500 to a fatal error only when it doesn't display it
            'display_errors=0',
            'session.save_handler=files',
            'session.save_path=' . self::quote($sessionPath),
            'upload_tmp_dir=' . self::quote($directory),
        ];

        return [
            $this->phpExecutable,
            ...array_merge(...array_map(static fn (string $option): array => ['-d', $option], $options)),
            ...$this->phpOptions,
            '-S', '127.0.0.1:0',
            '-t', $this->documentRoot,
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'router.php',
        ];
    }

    /**
     * PHP reads the value of an option as the one of an ini file.
     */
    private static function quote(string $value): string
    {
        return '"' . addcslashes($value, '"\\$') . '"';
    }

    /**
     * What the router needs to know. It removes the file before the script runs.
     */
    private static function getContextFile(string $directory): string
    {
        return $directory . DIRECTORY_SEPARATOR . 'context';
    }

    private static function getSessionFile(string $directory): string
    {
        return $directory . DIRECTORY_SEPARATOR . 'session';
    }

    private function getDirectory(): string
    {
        if ($this->directory !== null) {
            return $this->directory;
        }

        $directory = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'n5s-http-cli-' . bin2hex(random_bytes(8));
        self::createDirectory($directory);
        $this->directory = $directory;
        self::createDirectory($directory . DIRECTORY_SEPARATOR . 'sessions');

        // A fatal error runs the shutdown functions and not the destructors
        $server = WeakReference::create($this);
        register_shutdown_function(static function () use ($server): void {
            $server->get()?->shutdown();
        });

        return $directory;
    }

    private static function createDirectory(string $directory): void
    {
        if (! @mkdir($directory, 0700)) {
            throw new TransportException(sprintf('Could not create the directory "%s".', $directory));
        }
    }

    private static function writeFile(string $file, string $contents): void
    {
        if (@file_put_contents($file, $contents) !== strlen($contents)) {
            throw new TransportException(sprintf('Could not write the file "%s".', $file));
        }
    }

    /**
     * Leave no process and no file.
     */
    private function shutdown(): void
    {
        // A copy of the process, made with pcntl_fork(), has this object too
        if (self::getProcessId() !== $this->processId) {
            return;
        }

        foreach ($this->requests as ['connection' => $connection]) {
            $this->stop($connection);
        }

        if ($this->directory !== null) {
            self::removeDirectory($this->directory);
            $this->directory = null;
        }
    }

    private static function getProcessId(): int|false
    {
        // Some hosts disable it
        return function_exists('getmypid') ? getmypid() : false;
    }

    /**
     * Not with symfony/filesystem, which would be one more dependency for this only.
     */
    private static function removeDirectory(string $directory): void
    {
        try {
            // It never gives the parent directory. Read at once: removing a file while reading could skip others.
            $paths = array_keys(iterator_to_array(new FilesystemIterator($directory)));
        } catch (UnexpectedValueException) {
            // The script can remove files too
            return;
        }

        foreach ($paths as $path) {
            if (is_dir($path) && ! is_link($path)) {
                self::removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
