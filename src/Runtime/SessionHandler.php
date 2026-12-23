<?php

declare(strict_types=1);

namespace n5s\HttpCli\Runtime;

use SessionHandlerInterface;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * Session handler for CLI environment.
 *
 * Provides session persistence for scripts executed via Client.
 * Initializes $_SESSION with data passed from the parent process, and sends
 * the headers of the session via HeaderHandler: PHP sends them itself, but
 * the CLI drops them.
 *
 * It also implements the session ID interfaces, which PHP 8.6 warns about
 * when they are missing and PHP 9 will require. The warning would end up in
 * the response when display_errors is on, and the output it starts would
 * keep this handler from being installed.
 */
final class SessionHandler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
{
    /**
     * The ID PHP holds, null before the first session and once it is destroyed. PHP keeps it when a session is closed: the
     * next session_start() then sends it again, even if it first came from the request cookies.
     */
    private ?string $lastId = null;

    /**
     * Whether PHP uses this handler: the script may have installed its own.
     */
    private bool $isUsed = false;

    /**
     * @param array<string, mixed> $initialSession
     */
    public function __construct(
        private readonly array $initialSession
    ) {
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
        // The function the script called: session_start(), session_reset() or session_regenerate_id()
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? null;
        $this->isUsed = true;

        if ($caller === 'session_regenerate_id') {
            $this->sendCookie($id);

            // PHP ignores what is read here, the script keeps the $_SESSION it has
            return '';
        }

        if ($caller === 'session_start') {
            $this->sendStartHeaders($id);
        }

        $_SESSION = $this->initialSession;

        $encoded = session_encode();

        return $encoded !== false ? $encoded : '';
    }

    public function write(string $id, string $data): bool
    {
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->lastId = null;

        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }

    public function create_sid(): string
    {
        // 32 hexadecimal characters: valid for every session.sid_bits_per_character value
        return bin2hex(random_bytes(16));
    }

    public function validateId(string $id): bool
    {
        // The session data comes from the client, whatever the ID
        return true;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return true;
    }

    /**
     * Send the headers of a session that PHP started with another handler, which nothing tells when it happens: this is
     * called before each use of the headers, so that they come in the same order.
     */
    public function sendMissingHeaders(): void
    {
        $id = (string) session_id();

        // PHP defines SID when it starts a session. Before that, the ID is only one the script chose with session_id().
        if ($this->isUsed || $id === '' || $id === $this->lastId || ! defined('SID')) {
            return;
        }

        if ($this->lastId === null) {
            $this->sendStartHeaders($id);
        } else {
            $this->sendCookie($id);
        }
    }

    private function sendStartHeaders(string $id): void
    {
        if ($this->lastId === null && ($_COOKIE[session_name()] ?? null) === $id) {
            // The browser sent this ID. PHP sends it again if the script also gave it to session_id(), nothing tells it here.
            $this->lastId = $id;
        } else {
            $this->sendCookie($id);
        }

        $this->sendCacheHeaders();
    }

    private function sendCookie(string $id): void
    {
        $this->lastId = $id;
        $name = (string) session_name();

        // PHP 8.2 accepts a name with these characters, then warns and starts the session without a cookie
        if (! filter_var(ini_get('session.use_cookies'), FILTER_VALIDATE_BOOL) || strpbrk($name, "=,;.[ \t\r\n\013\014") !== false) {
            return;
        }

        $params = session_get_cookie_params();

        HeaderHandler::getInstance()->replaceSessionCookie($name, Cookie::format($name, urlencode($id), [
            'expires' => $params['lifetime'] > 0 ? Cookie::formatDate(time() + $params['lifetime']) : '',
            'Max-Age' => $params['lifetime'] > 0 ? (string) $params['lifetime'] : '',
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            // Unknown, so false, before PHP 8.5
            'Partitioned' => filter_var(ini_get('session.cookie_partitioned'), FILTER_VALIDATE_BOOL),
            'HttpOnly' => $params['httponly'],
            'SameSite' => $params['samesite'],
        ]));
    }

    /**
     * Send the headers that session_cache_limiter() describes.
     */
    private function sendCacheHeaders(): void
    {
        $maxAge = (int) session_cache_expire() * 60;
        $expired = 'Expires: Thu, 19 Nov 1981 08:52:00 GMT';
        $lastModified = 'Last-Modified: ' . Cookie::formatDate((int) getlastmod());

        $headers = match (strtolower((string) session_cache_limiter())) {
            'nocache' => [$expired, 'Cache-Control: no-store, no-cache, must-revalidate', 'Pragma: no-cache'],
            'public' => ['Expires: ' . Cookie::formatDate(time() + $maxAge), 'Cache-Control: public, max-age=' . $maxAge, $lastModified],
            'private' => [$expired, 'Cache-Control: private, max-age=' . $maxAge, $lastModified],
            'private_no_expire' => ['Cache-Control: private, max-age=' . $maxAge, $lastModified],
            default => [],
        };

        foreach ($headers as $header) {
            HeaderHandler::getInstance()->header($header);
        }
    }
}
