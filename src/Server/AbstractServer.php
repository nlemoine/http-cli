<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use BadMethodCallException;
use InvalidArgumentException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\TransferOptions;
use stdClass;
use Throwable;
use WeakReference;

/**
 * Gives a process of PHP to each request, in the order of their turns, and moves the requests together. A child class
 * knows how PHP is started, and how it says that it listens and that a response is over.
 *
 * Nothing is left when the current process ends, even with a fatal error, unless a signal kills it.
 *
 * @template TConnection of Connection
 *
 * @internal
 */
abstract class AbstractServer implements ServerInterface
{
    /**
     * File of the directory of a process that holds the given session, for both directions
     */
    protected const string SESSION_FILE = 'session';

    /**
     * Seconds left to the process to end by itself once the response is sent
     */
    private const float EXIT_TIMEOUT = 0.05;

    /**
     * Seconds left to a process that closes the connection to say that the response is over, or to die
     */
    private const float CLOSE_TIMEOUT = 1.0;

    /**
     * @var array<int, array{connection: TConnection, process: ServerProcess, maxHostConnections: int, processId: int|false, files: array<string, string>, session: array<mixed>|null}>
     *      Requests that are not over, by ID of their connection and in the order of their turns. The ones whose process is
     *      started come first, then the ones that wait. The process ID is the one of the caller. The files are the ones
     *      that PHP needs, by name.
     */
    private array $requests = [];

    /**
     * What this object keeps on the disk: the sessions of PHP, and the directory of each process
     */
    private ?TemporaryDirectory $directory = null;

    private IdleProcessPool $idleProcesses;

    /**
     * ID of the process that has created the directory. A copy of it, made with pcntl_fork(), has this object too.
     */
    private int|false $processId = false;

    /**
     * Whether the current process ends. The destructors of the application can still send requests.
     */
    private bool $isShutDown = false;

    /**
     * @param list<string> $phpOptions
     * @param array<string, string|false> $env
     */
    protected function __construct(
        protected ?string $phpExecutable,
        private readonly array $phpOptions,
        protected readonly array $env,
    ) {
        if ($phpExecutable === '') {
            throw new InvalidArgumentException('The PHP executable must not be empty.');
        }

        $this->idleProcesses = new IdleProcessPool();
    }

    public function __destruct()
    {
        $this->shutdown();
    }

    /**
     * A clone has the same parameters, but neither the requests, the processes nor the files of the original.
     */
    public function __clone()
    {
        $this->requests = [];
        $this->directory = null;
        $this->idleProcesses = new IdleProcessPool();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new BadMethodCallException('Cannot serialize ' . static::class);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new BadMethodCallException('Cannot unserialize ' . static::class);
    }

    /**
     * @internal
     */
    public function select(float $timeout): void
    {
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
            ['connection' => $connection, 'process' => $process] = $this->requests[$id];

            if ($connection->isInCallback()) {
                continue;
            }

            $socket = $connection->getSocket();
            $isBusy = $isBusy || $process->hasOutput();

            if ($socket === null || $connection->isEnded()) {
                $isBusy = true;

                continue;
            }

            $read[$id] = $socket;

            if ($connection->isSending()) {
                $write[$id] = $socket;
            }
        }

        $wait = (int) (1e6 * min(max($timeout, 0.0), $isBusy ? 0.001 : 0.01));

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
        if (isset($this->requests[$id]) && $this->requests[$id]['processId'] === ServerProcess::getCallerId()) {
            $this->close($id, new TransportException('The request was canceled.'));
        }
    }

    /**
     * Open the connection if PHP listens. It is called until it does, or until the process ends.
     *
     * @param TConnection $connection
     * @throws TransportException
     */
    abstract protected function connect(Connection $connection, ServerProcess $process): void;

    /**
     * Whether PHP says that it has sent the whole response. It does once the script has ended.
     *
     * @param TConnection $connection
     */
    abstract protected function isResponseSent(Connection $connection, ServerProcess $process): bool;

    /**
     * Check a response that PHP has sent, once everything is received.
     *
     * @param TConnection $connection
     * @throws TransportException
     */
    abstract protected function finish(Connection $connection, ServerProcess $process): void;

    /**
     * What PHP and the script wrote to the error output, without what comes from the server itself.
     *
     * @param TConnection $connection
     */
    abstract protected function getErrorOutput(Connection $connection, ServerProcess $process): string;

    /**
     * Start PHP for a request, or make it wait for its turn.
     *
     * @param TConnection $connection
     * @param array<string, string> $files Contents of the files to write in the directory of the process, by name
     * @return TConnection
     * @throws InvalidArgumentException When the session can't be sent
     * @throws TransportException
     */
    protected function add(Connection $connection, ServerProcess $process, array $files, TransferOptions $options, int $maxHostConnections): Connection
    {
        $id = spl_object_id($connection);
        $this->requests[$id] = [
            'connection' => $connection,
            'process' => $process,
            'maxHostConnections' => $maxHostConnections,
            'processId' => ServerProcess::getCallerId(),
            'files' => $options->session === null ? $files : $files + [
                self::SESSION_FILE => self::serialize($options->session),
            ],
            'session' => $options->session,
        ];

        if ($this->getNextId() === $id) {
            try {
                $this->startProcess($id);
            } catch (Throwable $e) {
                $this->requests[$id]['process']->stop();
                unset($this->requests[$id]);

                throw $e;
            }
        }

        return $connection;
    }

    /**
     * @return TemporaryDirectory The one of a new process, that is created when it starts
     */
    protected function getProcessDirectory(): TemporaryDirectory
    {
        // A short name: the path of a Unix socket is limited
        return new TemporaryDirectory($this->getDirectory()->getPath(bin2hex(random_bytes(4))));
    }

    /**
     * @param array<string, string> $settings Entries of php.ini, on top of the ones of every server
     * @return list<string> Arguments for the PHP binary. The ones of the user win.
     */
    protected function getPhpOptions(TemporaryDirectory $processDirectory, array $settings): array
    {
        $sessionPath = $this->getDirectory()->getPath('sessions');
        $settings += [
            // It costs more than it saves for a single request
            'opcache.enable' => '0',
            // PHP answers with a 500 to a fatal error only when it doesn't display it
            'display_errors' => '0',
            // Off without a php.ini: the message of the error would be nowhere
            'log_errors' => '1',
            'session.save_handler' => 'files',
            // PHP looks for a depth and a mode before the first ones, these are the default values
            'session.save_path' => str_contains($sessionPath, ';') ? '0;600;' . $sessionPath : $sessionPath,
            'upload_tmp_dir' => $processDirectory->path,
        ];

        return [...self::getSettingOptions($settings), ...$this->phpOptions];
    }

    /**
     * @param array<string, string> $settings
     * @return list<string>
     */
    protected static function getSettingOptions(array $settings): array
    {
        $options = [];

        foreach ($settings as $name => $value) {
            // PHP reads the value of an option as the one of an ini file
            array_push($options, '-d', $name . '="' . addcslashes($value, '"\\$') . '"');
        }

        return $options;
    }

    /**
     * @param array<mixed> $data
     * @throws InvalidArgumentException When it holds a closure for example
     */
    protected static function serialize(array $data): string
    {
        try {
            return serialize($data);
        } catch (Throwable $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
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
     * The requests that have a process, without the ones whose callback runs.
     */
    private function countRunningRequests(): int
    {
        return count(array_filter($this->getStartedIds(), fn (int $id): bool => ! $this->requests[$id]['connection']->isInCallback()));
    }

    /**
     * Give a process to a request that has its turn.
     *
     * @throws TransportException
     */
    private function startProcess(int $id): void
    {
        ['connection' => $connection, 'process' => $newProcess, 'files' => $files, 'maxHostConnections' => $maxHostConnections] = $this->requests[$id];
        $connection->startTimer();

        while (($process = $this->idleProcesses->take($newProcess)) !== null) {
            $this->requests[$id]['process'] = $process;
            $this->connect($connection, $process);

            if ($connection->getSocket() !== null) {
                break;
            }

            // It has ended before it could get anything of this request
            $process->stop();
        }

        if ($process === null) {
            $this->requests[$id]['process'] = $process = $newProcess;
            $process->start();
            $this->idleProcesses->reduce($maxHostConnections - $this->countRunningRequests());
        }

        // PHP reads them when it gets the request
        foreach ($files as $name => $contents) {
            $process->directory->write($name, $contents);
        }

        // Not when the caller waits for the response, which can be later: PHP can already work
        $connection->write();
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

        if ($processId !== ServerProcess::getCallerId()) {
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
     *
     * @param TConnection $connection
     */
    private function transfer(int $id, Connection $connection, ServerProcess $process): void
    {
        $isRunning = $process->isRunning();

        if ($connection->getSocket() === null) {
            if (! $isRunning) {
                throw new ConnectException('PHP ended before it could receive the request: ' . trim($process->getErrorOutput()));
            }

            $this->connect($connection, $process);
        }

        // Known before the socket is read: everything has arrived then, however late the caller reads it
        $isSent = ! $isRunning || $this->isResponseSent($connection, $process);
        $connection->write();
        $connection->read();

        // A callback has given up the request
        if ($connection->isClosed()) {
            return;
        }

        // Another program can keep the connection open, when the script has started one. A process that is kept has more
        // time: it only closes the connection when it is ready, and costs more to replace.
        if ($connection->isEnded() || ($isSent && $connection->getIdleTime() > ($connection->isServerReady() === null ? 0.1 : self::CLOSE_TIMEOUT))) {
            $this->end($id, $connection, $process);

            return;
        }

        // What was just read can say it too
        if (! $isSent && ! $this->isResponseSent($connection, $process)) {
            $connection->checkTimeout();
        }
    }

    /**
     * End a request whose server has closed the connection, once it is known whether the server did it on purpose.
     *
     * @param TConnection $connection
     */
    private function end(int $id, Connection $connection, ServerProcess $process): void
    {
        // An exit code would not tell more: on Windows, there is none but the one of a process that was stopped
        $isComplete = $this->isResponseSent($connection, $process);

        if ($process->isRunning()) {
            $timeout = match (true) {
                ! $isComplete => self::CLOSE_TIMEOUT,
                // It waits for another request
                $connection->isServerReady() === true => 0.0,
                // The process never ends by itself there
                DIRECTORY_SEPARATOR === '\\' => 0.0,
                default => self::EXIT_TIMEOUT,
            };

            if ($connection->getIdleTime() < $timeout) {
                return;
            }
        }

        if ($isComplete) {
            $this->finish($connection, $process);
        } elseif ($connection->isStarted()) {
            throw new TransportException('PHP ended in the middle of the response.');
        } else {
            // As a web server does when the process of the script dies
            $connection->receive("HTTP/1.1 500 Internal Server Error\r\n\r\n");
        }

        $this->close($id);
    }

    /**
     * Stop the process of a request, or keep it for another one, and give the result to its connection.
     */
    private function close(int $id, ?Throwable $exception = null): void
    {
        if (! isset($this->requests[$id])) {
            return;
        }

        ['connection' => $connection, 'process' => $process, 'maxHostConnections' => $maxHostConnections] = $this->requests[$id];
        $isKept = $connection->isServerReady() === true;
        $session = $exception === null ? $this->readSession($id) : null;
        unset($this->requests[$id]);

        if (! $isKept) {
            // It gives the rest of the error output too
            $process->stop();
        }

        $errorOutput = $this->getErrorOutput($connection, $process);

        if ($isKept) {
            $this->idleProcesses->add($process);
            $this->idleProcesses->reduce($maxHostConnections - $this->countRunningRequests());
        }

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
        ['session' => $session, 'files' => $files, 'process' => $process] = $this->requests[$id];

        if ($session === null) {
            return null;
        }

        $data = (string) @file_get_contents($process->directory->getPath(self::SESSION_FILE));

        if ($data === $files[self::SESSION_FILE]) {
            return $session;
        }

        // The script can write anything there
        $data = @unserialize($data, [
            'allowed_classes' => [stdClass::class],
        ]);

        // An enum that the calling process can't load makes the whole session unreadable. The page itself is fine, so the
        // response is kept.
        return is_array($data) ? $data : [];
    }

    private function getDirectory(): TemporaryDirectory
    {
        // The system can clean its temporary files. After pcntl_fork(), the other process can end first.
        if ($this->directory !== null && is_dir($this->directory->path)) {
            return $this->directory;
        }

        $directory = new TemporaryDirectory((realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'n5s-http-cli-' . bin2hex(random_bytes(8)));
        $directory->create();
        $this->directory = $directory;
        $this->processId = ServerProcess::getCallerId();
        (new TemporaryDirectory($directory->getPath('sessions')))->create();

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

    /**
     * Leave no process and no file.
     */
    private function shutdown(): void
    {
        $this->isShutDown = true;

        foreach ($this->requests as ['connection' => $connection]) {
            $this->stop($connection);
        }

        $this->idleProcesses->reduce(0);

        if ($this->directory !== null && ServerProcess::getCallerId() === $this->processId) {
            $this->directory->remove();
            $this->directory = null;
        }
    }
}
