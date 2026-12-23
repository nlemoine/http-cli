<?php

declare(strict_types=1);

use n5s\HttpCli\Runtime\Cookie;
use n5s\HttpCli\Runtime\HeaderHandler;
use n5s\HttpCli\Runtime\UploadedFiles;

/**
 * Global function wrappers for CLI environment.
 *
 * This file is loaded via auto_prepend_file in child processes where
 * Composer autoloading is not available. It requires the HeaderHandler
 * class directly and creates global function wrappers.
 */

require_once __DIR__ . '/Cookie.php';
require_once __DIR__ . '/HeaderHandler.php';
require_once __DIR__ . '/UploadedFiles.php';

// Initialize the singleton instance
new HeaderHandler();

if (! function_exists('header')) {
    function header(string $header, bool $replace = true, int $http_response_code = 0): void
    {
        HeaderHandler::getInstance()->header($header, $replace, $http_response_code);
    }
}

if (! function_exists('header_remove')) {
    function header_remove(?string $name = null): void
    {
        HeaderHandler::getInstance()->header_remove($name);
    }
}

if (! function_exists('headers_list')) {
    /** @return array<int, string> */
    function headers_list(): array
    {
        return HeaderHandler::getInstance()->headers_list();
    }
}

if (! function_exists('headers_sent')) {
    function headers_sent(?string &$filename = null, ?int &$line = null): bool
    {
        return HeaderHandler::getInstance()->headers_sent($filename, $line);
    }
}

if (! function_exists('http_response_code')) {
    function http_response_code(int $response_code = 0): int|bool
    {
        return HeaderHandler::getInstance()->http_response_code($response_code);
    }
}

if (! function_exists('setcookie')) {
    /** @param array<mixed>|int|null $expires_or_options */
    function setcookie(?string $name, ?string $value = '', array|int|null $expires_or_options = 0, ?string $path = '', ?string $domain = '', ?bool $secure = false, ?bool $httponly = false): bool
    {
        return Cookie::send('setcookie', func_num_args(), $name, $value, $expires_or_options, $path, $domain, $secure, $httponly);
    }
}

if (! function_exists('setrawcookie')) {
    /** @param array<mixed>|int|null $expires_or_options */
    function setrawcookie(?string $name, ?string $value = '', array|int|null $expires_or_options = 0, ?string $path = '', ?string $domain = '', ?bool $secure = false, ?bool $httponly = false): bool
    {
        return Cookie::send('setrawcookie', func_num_args(), $name, $value, $expires_or_options, $path, $domain, $secure, $httponly);
    }
}

if (! function_exists('php_sapi_name')) {
    function php_sapi_name(): string
    {
        return 'cgi-fcgi';
    }
}

if (! function_exists('is_uploaded_file')) {
    function is_uploaded_file(string $filename): bool
    {
        return UploadedFiles::isUploaded($filename);
    }
}

if (! function_exists('move_uploaded_file')) {
    function move_uploaded_file(string $from, string $to): bool
    {
        return UploadedFiles::move($from, $to);
    }
}
