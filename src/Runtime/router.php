<?php

declare(strict_types=1);

use n5s\HttpCli\Runtime\ArraySessionHandler;

// The built-in server runs this file for every request it receives, without Composer.
//
// The script runs in the global scope, as under any web server, and must not find a variable of this file there: this is
// why everything is in functions that are called at once.
(static function (mixed $result): void {
    $bufferedLength = array_sum(array_column(ob_get_status(true), 'buffer_used'));

    if ($result !== false || headers_sent() || $bufferedLength > 0 || http_response_code() !== 200) {
        return;
    }

    foreach (headers_list() as $header) {
        if (stripos($header, 'X-Powered-By:') !== 0) {
            return;
        }
    }

    // Many front controllers return false to let the built-in server send a static file. It can't here: it would look
    // for the path with the secret in it.
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "The script left this file to the web server: enable StaticFiles to get it.\n";
})(require (static function (): string {
    $file = get_cfg_var('n5s_http_cli.context');
    // Silenced: without a valid value, nobody has the secret. A file that can't be read is for the log.
    $context = is_string($file) ? @unserialize((string) file_get_contents($file), [
        'allowed_classes' => false,
    ]) : null;
    $secret = is_array($context) && is_string($context['secret'] ?? null) ? $context['secret'] : '';
    $segment = explode('/', (string) ($_SERVER['REQUEST_URI'] ?? ''), 3)[1] ?? '';

    // Any program of the machine can connect to the port
    if ($secret === '' || ! hash_equals($secret, $segment)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        exit("Forbidden.\n");
    }

    // Neither the script nor the programs it runs get what is only for this file
    if (function_exists('unlink')) {
        @unlink($file);
    }

    // The URL as the client wrote it. PHP leaves the query string out when there is none, the other servers don't.
    $_SERVER['REQUEST_URI'] = substr($_SERVER['REQUEST_URI'], strlen($secret) + 1);
    $_SERVER['QUERY_STRING'] ??= '';

    // Set by name: PHP fills $_SERVER when it compiles a file that names it
    foreach ($context['server'] as $name => $value) {
        if ($value === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $value;
        }
    }

    if (isset($context['session']) && function_exists('session_set_save_handler')) {
        require __DIR__ . '/ArraySessionHandler.php';

        // With session.auto_start, PHP has already started a session in its own files, and no longer accepts a handler.
        // Started again, it keeps its ID and the cookie that goes with it.
        $isStarted = session_status() === PHP_SESSION_ACTIVE;

        if ($isStarted) {
            session_abort();
        }

        // Without the shutdown function: PHP writes the session after the ones of the script, as it does with its files
        session_set_save_handler(new ArraySessionHandler($context['session']), false);

        if ($isStarted) {
            session_start();
        }
    }

    if (function_exists('stream_wrapper_register') && function_exists('stream_wrapper_unregister')) {
        // When nobody reads the response for more than ten seconds, PHP drops the rest of it and says nothing. A stream
        // is the last thing it closes, once the output buffers are sent: this one tells the client.
        $wrapper = new class() {
            /**
             * @var resource|null
             */
            public $context;

            private string $file;

            public function stream_open(string $path): bool
            {
                $this->file = substr($path, strlen('n5s-http-cli://'));

                return true;
            }

            public function stream_close(): void
            {
                if (connection_aborted() === 1) {
                    @file_put_contents($this->file, '');
                }
            }
        };
        stream_wrapper_register('n5s-http-cli', $wrapper::class);
        $stream = fopen('n5s-http-cli://' . dirname($file) . '/aborted', 'r');
        stream_wrapper_unregister('n5s-http-cli');
        // Keeps it open until the end of the request
        register_shutdown_function(static function (mixed $stream): void {
        }, $stream);
    }

    if (function_exists('posix_kill') && function_exists('getmypid')) {
        // The server ends its loop after the current request, even if nobody waits for the response any more
        posix_kill((int) getmypid(), 2 /* SIGINT, a constant of the pcntl extension */);
    }

    // As the other servers do: the built-in one stays in the directory where it was started
    if (function_exists('chdir')) {
        chdir(dirname($context['script']));
    }

    return $context['script'];
})());
