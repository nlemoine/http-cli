<?php

declare(strict_types=1);

namespace n5s\HttpCli\Runtime;

/**
 * Hands the status, headers and session of the response back to the client, through a file rather than the output, so
 * that nothing the script prints can change them.
 *
 * The file is written when the script ends, then kept up to date while PHP shuts down: the script's own shutdown
 * functions, its destructors and its output callbacks can still change the response, or fail.
 */
final class ResponseMetadata
{
    private const int FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /**
     * @var array{type: int, message: string, file: string, line: int}|null
     */
    private ?array $lastError = null;

    /**
     * Serialized once, not each time the file is written: that may run code of the script, or fail.
     */
    private string $session = '';

    /**
     * Whether PHP went through the shutdown functions and the destructors. A fatal error in one of them stops
     * everything: the client finds out from this and from the exit code.
     */
    private bool $complete = false;

    private readonly int|false $processId;

    public function __construct(
        private readonly HeaderHandler $headerHandler,
        private readonly string $file
    ) {
        $this->processId = getmypid();
    }

    /**
     * To call from the first shutdown function, so that the script's own ones see the status of a fatal error.
     */
    public function handBack(): void
    {
        $this->detectFatalError();
        $this->session = serialize(session_status() === PHP_SESSION_ACTIVE ? $_SESSION ?? [] : []);
        $this->write();

        $this->headerHandler->onChange($this->write(...));
        LastDestructor::register($this->complete(...));
    }

    private function complete(): void
    {
        // An uncaught exception doesn't stop PHP as other fatal errors do
        $this->detectFatalError();

        // Keeps the session seen before when a shutdown function closed it
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->session = serialize($_SESSION ?? []);
        }

        $this->complete = true;
        $this->write();
    }

    /**
     * As PHP does under a web server, a fatal error turns a 200 into a 500. PHP leaves the 200 when display_errors is
     * on. Not here: the CLI turns it on by default, and a script that died would look like a success.
     */
    private function detectFatalError(): void
    {
        $error = error_get_last();

        // The same error as before was already taken into account, and the script may have changed the status since
        if ($error === $this->lastError) {
            return;
        }

        $this->lastError = $error;

        if ((($error['type'] ?? 0) & self::FATAL_ERRORS) !== 0 && $this->headerHandler->getResponseStatus() === 200) {
            $this->headerHandler->sendFatalErrorStatus();
        }
    }

    private function write(): void
    {
        // A process forked by the script goes through its own shutdown: the response is the one of its parent
        if (getmypid() !== $this->processId) {
            return;
        }

        // Silenced: a warning would end up in the response body. The client falls back to defaults if the file is empty.
        @file_put_contents($this->file, serialize([
            'status' => $this->headerHandler->getResponseStatus(),
            'headers' => $this->headerHandler->getResponseHeaders(),
            'session' => $this->session,
            'complete' => $this->complete,
        ]));
    }
}
