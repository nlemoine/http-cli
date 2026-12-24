<?php

declare(strict_types=1);

use n5s\HttpCli\Runtime\ArraySessionHandler;

// php-cgi runs this file before the script when the client gives a session, without Composer.
//
// The script runs in the global scope and must not find a variable of this file there: this is why everything is in a
// function that is called at once.
(static function (): void {
    $file = get_cfg_var('n5s_http_cli.session');

    if (! is_string($file)) {
        return;
    }

    // Tells the client that the setting of this file was not replaced
    fopen(dirname($file) . '/prepended', 'c');

    if (function_exists('session_set_save_handler')) {
        require __DIR__ . '/ArraySessionHandler.php';
        ArraySessionHandler::register($file);
    }
})();
