<?php

declare(strict_types=1);

namespace n5s\HttpCli\Runtime;

use SessionHandlerInterface;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * Stores the session of one request: it starts with the array of the client, and the client gets the result.
 *
 * Only the storage is here. PHP does the rest itself: the name and the ID of the session, its cookie, its cache headers.
 *
 * @internal
 */
final class ArraySessionHandler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
{
    private readonly int|false $processId;

    /**
     * The session in the format of PHP, null until the script starts it
     */
    private ?string $encoded = null;

    /**
     * @param string $file The serialized array. The client creates the file, reads it after the request and removes it.
     */
    public function __construct(
        private readonly string $file,
    ) {
        $this->processId = self::getProcessId();
    }

    /**
     * @param string $file As for the constructor
     */
    public static function register(string $file): void
    {
        // With session.auto_start, PHP has already started a session in its own files, and no longer accepts a handler.
        // Started again, it keeps its ID and the cookie that goes with it.
        $isStarted = session_status() === PHP_SESSION_ACTIVE;

        if ($isStarted) {
            session_abort();
        }

        // Without the shutdown function: PHP writes the session after the ones of the script, as it does with its files
        session_set_save_handler(new self($file), false);

        if ($isStarted) {
            session_start();
        }
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        // Not before: the objects of the session may need the autoloader of the script
        return $this->encoded ??= $this->load();
    }

    public function write(string $id, string $data): bool
    {
        // For the next session_start() of the same request
        $this->encoded = $data;

        return $this->save($_SESSION ?? []);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }

    public function destroy(string $id): bool
    {
        $this->encoded = '';

        return $this->save([]);
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }

    public function create_sid(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function validateId(string $id): bool
    {
        // The data comes from the client, whatever the ID
        return true;
    }

    private function load(): string
    {
        $data = @file_get_contents($this->file);
        $data = $data === false ? [] : unserialize($data);

        if (! is_array($data) || $data === []) {
            return '';
        }

        // session_encode() writes $_SESSION in the format that PHP is about to read
        $current = $_SESSION ?? null;
        $_SESSION = $data;
        $encoded = session_encode();

        if ($current !== null) {
            $_SESSION = $current;
        }

        if ($encoded === false && PHP_VERSION_ID < 80500) {
            // PHP says it itself since this version. The usual reason is a "|" in a key.
            trigger_error(sprintf('The given session is lost: the "%s" serialize handler can not store its keys.', ini_get('session.serialize_handler')), E_USER_WARNING);
        }

        return (string) $encoded;
    }

    /**
     * @param array<mixed> $data
     */
    private function save(array $data): bool
    {
        // A copy of the process, made by the script with pcntl_fork()
        if (self::getProcessId() !== $this->processId) {
            return true;
        }

        // Never created here: the client may have stopped waiting and removed it, nobody would remove a new one
        $handle = @fopen($this->file, 'r+');

        if ($handle === false) {
            return true;
        }

        $serialized = serialize($data);
        $isSaved = flock($handle, LOCK_EX) && ftruncate($handle, 0) && fwrite($handle, $serialized) === strlen($serialized);
        fclose($handle);

        return $isSaved;
    }

    private static function getProcessId(): int|false
    {
        // Some hosts disable it
        return function_exists('getmypid') ? getmypid() : false;
    }
}
