<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use BadMethodCallException;
use FilesystemIterator;
use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use stdClass;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;
use UnexpectedValueException;
use WeakReference;

/**
 * Runs each script with its own `php -S`, which listens on a port of 127.0.0.1 and ends after one request.
 *
 * Its constructor is public API, its methods are internal: a user chooses a server for a client, he doesn't write one.
 *
 * Nothing is left when the current process ends, even with a fatal error. Only a signal that kills it leaves the servers
 * that have not received their request yet, and the private directory.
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

    /**
     * Bytes kept of what a script writes to the error output: the last ones
     */
    private const int MAX_ERROR_OUTPUT_SIZE = 1024 * 1024;

    private const string ADDRESS = '127\.0\.0\.1:\d+';

    /**
     * @var array<int, array{connection: Connection, process: Process, maxHostConnections: int, errorOutput: string, processId: int|false, secret: string, directory: string, context: string, session: array{array<mixed>, string}|null}>
     *      Requests that are not over, by ID of their connection and in the order of their turns. The ones whose process is
     *      started come first, then the ones that wait. The process ID is the one of the caller. The context is what the
     *      router needs. A session is the given array and its serialized form.
     */
    private array $requests = [];

    /**
     * What this object keeps on the disk: the sessions of PHP, and a directory for each request that is not over
     */
    private ?string $directory = null;

    /**
     * ID of the process that has created the directory. A copy of it, made with pcntl_fork(), has this object too.
     */
    private int|false $processId = false;

    private bool $hasOutput = false;

    /**
     * Whether the current process ends. The destructors of the application can still send requests.
     */
    private bool $isShutDown = false;

    /**
     * @param string|null $phpExecutable PHP 8.3 at least. Null finds the one of the current process, at the first request. A
     *                                   relative path with a separator starts from the document root of the request.
     * @param list<string> $phpOptions Arguments for the PHP binary, such as ['-d', 'memory_limit=256M']. They win over the
     *                                 ones set here. Not -q: the script would send no headers.
     * @param array<string, string|false> $env Environment variables of PHP, on top of the ones of the current process.
     *                                         False removes one.
     */
    public function __construct(
        private ?string $phpExecutable = null,
        private readonly array $phpOptions = [],
        private readonly array $env = [],
    ) {
        if ($phpExecutable === '') {
            throw new InvalidArgumentException('The PHP executable must not be empty.');
        }
    }

    public function __destruct()
    {
        $this->shutdown();
    }

    /**
     * A clone has the same parameters, but neither the requests nor the files of the original.
     */
    public function __clone()
    {
        $this->requests = [];
        $this->directory = null;
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new BadMethodCallException('Cannot serialize ' . self::class);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new BadMethodCallException('Cannot unserialize ' . self::class);
    }

    /**
     * @internal
     */
    public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        $secret = bin2hex(random_bytes(16));
        $connection = new Connection($request, $secret, $options);
        $id = spl_object_id($connection);
        $session = $options->session === null ? null : [$options->session, self::serialize($options->session)];
        $directory = $this->getDirectory() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8));
        $process = new Process($this->getCommand($directory, $documentRoot), $documentRoot, [
            // The server would start that many processes
            'PHP_CLI_SERVER_WORKERS' => false,
        ] + $this->env, timeout: null);
        // The process would keep everything
        $process->disableOutput();
        $this->requests[$id] = [
            'connection' => $connection,
            'process' => $process,
            'maxHostConnections' => $maxHostConnections,
            'errorOutput' => '',
            'processId' => self::getProcessId(),
            'secret' => $secret,
            'directory' => $directory,
            'context' => self::serialize([
                'secret' => $secret,
                'script' => $script->realPath,
                // The one of the link when the script is a symbolic link, as for the other servers
                'directory' => dirname($documentRoot . $script->scriptName),
                'server' => $serverParams,
                'session' => $session === null ? null : self::getSessionFile($directory),
            ]),
            'session' => $session,
        ];

        if ($this->getNextId() === $id) {
            try {
                $this->startProcess($id);
            } catch (Throwable $e) {
                unset($this->requests[$id]);
                self::removeDirectory($directory);

                throw $e;
            }
        }

        return $connection;
    }

    /**
     * @internal
     */
    public function select(float $timeout): void
    {
        $this->hasOutput = false;
        $read = $write = [];
        // A pipe can't be waited for on every system. A shorter wait lets PHP go on when it has filled it.
        $isBusy = false;

        foreach ($this->getStartedIds() as $id) {
            $this->update($id);
        }

        while (($id = $this->getNextId()) !== null) {
            // It ends the requests of another process, of which this one is a copy: they must not run twice
            $this->update($id);

            if (! isset($this->requests[$id])) {
                continue;
            }

            try {
                $this->startProcess($id);
            } catch (Throwable $e) {
                $this->close($id, $e);
            }
        }

        // Only now: a callback can start and end other requests
        foreach ($this->getStartedIds() as $id) {
            $connection = $this->requests[$id]['connection'];

            if ($connection->isInCallback()) {
                continue;
            }

            $socket = $connection->getSocket();

            if ($socket === null || $connection->isEnded()) {
                $isBusy = true;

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

    /**
     * @internal
     */
    public function stop(Connection $connection): void
    {
        $id = spl_object_id($connection);

        // Not the one of another process, of which this one is a copy
        if (isset($this->requests[$id]) && $this->requests[$id]['processId'] === self::getProcessId()) {
            $this->close($id, new TransportException('The request was canceled.'));
        }
    }

    /**
     * The requests whose process is started, without looking at the ones that wait: they can be many.
     *
     * @return list<int>
     */
    private function getStartedIds(): array
    {
        $ids = [];

        foreach ($this->requests as $id => ['process' => $process]) {
            if (! $process->isStarted()) {
                break;
            }

            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * The first request that waits for its turn, null when there is none or when it still has to wait.
     */
    private function getNextId(): ?int
    {
        $count = 0;

        foreach ($this->requests as $id => ['connection' => $connection, 'process' => $process, 'maxHostConnections' => $maxHostConnections]) {
            if (! $process->isStarted()) {
                return $count < $maxHostConnections ? $id : null;
            }

            // Its callback can wait for the next request, which would never have its turn
            if (! $connection->isInCallback()) {
                $count++;
            }
        }

        return null;
    }

    /**
     * @throws TransportException
     */
    private function startProcess(int $id): void
    {
        ['connection' => $connection, 'process' => $process, 'directory' => $directory, 'context' => $context, 'session' => $session] = $this->requests[$id];
        $connection->startTimer();
        self::createDirectory($directory);
        // The other users of the machine can read a command line, and Windows limits the size of the environment
        self::writeFile(self::getContextFile($directory), $context);

        if ($session !== null) {
            self::writeFile(self::getSessionFile($directory), $session[1]);
        }

        try {
            $process->start(function (string $type, string $data) use ($id): void {
                $this->hasOutput = true;

                if ($type === Process::ERR && isset($this->requests[$id])) {
                    $this->requests[$id]['errorOutput'] = substr($this->requests[$id]['errorOutput'] . $data, -self::MAX_ERROR_OUTPUT_SIZE);
                }
            });
        } catch (ExceptionInterface $e) {
            throw new ConnectException('Could not start PHP: ' . $e->getMessage(), 0, $e);
        }
    }

    private function update(int $id): void
    {
        // A callback of another request may have ended this one
        if (! isset($this->requests[$id])) {
            return;
        }

        ['connection' => $connection, 'process' => $process, 'processId' => $processId] = $this->requests[$id];

        // Its callback is using the server: this one goes on when it returns
        if ($connection->isInCallback()) {
            return;
        }

        if ($processId !== self::getProcessId()) {
            // This process is a copy of the one that waits for the response, and would take it
            unset($this->requests[$id]);
            $connection->close(exception: new TransportException('The request belongs to the process that has started it.'));

            return;
        }

        if (! $process->isStarted()) {
            // It waits for its turn
            return;
        }

        try {
            $this->transfer($id, $connection, $process);
        } catch (Throwable $e) {
            if ($connection->isClosed()) {
                // The callback has given up the request, then thrown
                $connection->close($connection->getErrorOutput(), exception: $e);
            }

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
            if ($isRunning && preg_match('#\(http://127\.0\.0\.1:(\d+)\) started#', $this->requests[$id]['errorOutput'], $matches) === 1) {
                $connection->open((int) $matches[1]);
            } elseif (! $isRunning) {
                throw new ConnectException('PHP ended before it could receive the request: ' . trim($this->getErrorOutput($id, false)));
            }
        }

        // Known before the socket is read: everything has arrived then, however late the caller reads it
        $isSent = ! $isRunning || $this->isResponseSent($id);
        $connection->write();
        $connection->read();

        // A callback has given up the request
        if ($connection->isClosed()) {
            return;
        }

        // Another program can keep the connection open, when the script has started one
        if ($connection->isEnded() || ($isSent && $connection->getIdleTime() > 0.1)) {
            $this->end($id, $connection, $process);

            return;
        }

        if (! $isSent) {
            $connection->checkTimeout();
        }
    }

    /**
     * Whether the server has ended the response. It writes it in its log just before it closes the connection, once the
     * script has ended.
     */
    private function isResponseSent(int $id): bool
    {
        ['connection' => $connection, 'errorOutput' => $errorOutput] = $this->requests[$id];

        return $connection->getSocket() !== null && str_contains($errorOutput, $connection->getLocalAddress() . ' Closing');
    }

    /**
     * End a request whose server has closed the connection, once it is known whether the server did it on purpose.
     */
    private function end(int $id, Connection $connection, Process $process): void
    {
        // An exit code would not tell more: on Windows, there is none but the one of a process that was stopped
        $isComplete = $this->isResponseSent($id);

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

        if (is_file(self::getAbortedFile($this->requests[$id]['directory']))) {
            throw new TransportException('PHP gave up the response, which nobody read for too long.');
        }

        if ($isComplete) {
            // An error of the server itself, which may close the connection without reading the whole body. Windows then
            // drops what it has received: the page of the error, or the whole response.
            $log = (string) strstr($this->requests[$id]['errorOutput'], $connection->getLocalAddress() . ' [');
            $isServerError = preg_match('#^\S+ \[(\d{3})]: #', $log, $matches) === 1;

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
        $session = $exception === null ? $this->readSession($id) : null;
        unset($this->requests[$id]);
        self::removeDirectory($directory);
        $connection->close($errorOutput, $session, $exception);

        if ($this->isShutDown && $this->requests === []) {
            $this->shutdown();
        }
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

        // An enum that the calling process can't load makes the whole session unreadable. The page itself is fine, so the
        // response is kept.
        return is_array($data) ? $data : [];
    }

    /**
     * @param bool $isFiltered Without what the server writes to its own log
     */
    private function getErrorOutput(int $id, bool $isFiltered): string
    {
        $output = $this->requests[$id]['errorOutput'];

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
    private function getCommand(string $directory, string $documentRoot): array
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
            $this->getPhpExecutable(),
            ...array_merge(...array_map(static fn (string $option): array => ['-d', $option], $options)),
            ...$this->phpOptions,
            '-S', '127.0.0.1:0',
            '-t', $documentRoot,
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'router.php',
        ];
    }

    private function getPhpExecutable(): string
    {
        return $this->phpExecutable ??= (new PhpExecutableFinder())->find() ?: throw new ConnectException('Could not find the PHP binary.');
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

    /**
     * Written by the router when PHP gives up the response.
     */
    private static function getAbortedFile(string $directory): string
    {
        return $directory . DIRECTORY_SEPARATOR . 'aborted';
    }

    private function getDirectory(): string
    {
        // The system can clean its temporary files. After pcntl_fork(), the other process can end first.
        if ($this->directory !== null && is_dir($this->directory)) {
            return $this->directory;
        }

        $directory = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'n5s-http-cli-' . bin2hex(random_bytes(8));
        self::createDirectory($directory);
        $this->directory = $directory;
        $this->processId = self::getProcessId();
        self::createDirectory($directory . DIRECTORY_SEPARATOR . 'sessions');

        // A fatal error runs the shutdown functions and not the destructors. Registered by another one to be the last: the
        // ones of the application can still wait for their requests.
        $server = WeakReference::create($this);
        register_shutdown_function(static function () use ($server): void {
            register_shutdown_function(static function () use ($server): void {
                $server->get()?->shutdown();
            });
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
        $this->isShutDown = true;

        foreach ($this->requests as ['connection' => $connection]) {
            $this->stop($connection);
        }

        if ($this->directory !== null && self::getProcessId() === $this->processId) {
            self::removeDirectory($this->directory);
            $this->directory = null;
        }
    }

    /**
     * @param array<mixed> $data
     * @throws InvalidArgumentException When it holds a closure for example
     */
    private static function serialize(array $data): string
    {
        try {
            return serialize($data);
        } catch (Throwable $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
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
