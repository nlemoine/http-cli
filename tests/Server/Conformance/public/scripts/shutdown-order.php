<?php
// Shutdown function, destructor and session write all run before the server answers
session_start(); $_SESSION['n'] = ($_SESSION['n'] ?? 0) + 1;
class D { public function __destruct() { echo 'destructor;'; } }
$d = new D();
register_shutdown_function(static function (): void { echo 'shutdown;'; });
echo 'body;';
