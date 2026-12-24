<?php

declare(strict_types=1);

/**
 * Prints what the script sees of the request, in JSON. Long values are replaced with their length and a hash.
 */
(static function (): void {
    $shorten = static function (mixed $value) use (&$shorten): mixed {
        if (is_array($value)) {
            $values = [];
            foreach ($value as $key => $item) {
                $values[is_string($key) && preg_match('//u', $key) !== 1 ? 'hex:' . bin2hex($key) : $key] = $shorten($item);
            }

            return count($values) > 200 ? sprintf('%d values, md5 %s', count($values), md5(serialize($values))) : $values;
        }

        if (is_string($value) && strlen($value) > 200) {
            return sprintf('%d bytes, md5 %s', strlen($value), md5($value));
        }

        return is_string($value) && preg_match('//u', $value) !== 1 ? 'hex:' . bin2hex($value) : $value;
    };
    $describeFile = static function (mixed $file) use (&$describeFile): mixed {
        if (is_array($file)) {
            return array_map($describeFile, $file);
        }

        return $file === '' ? '' : sprintf('%s, md5 %s', is_uploaded_file($file) ? 'uploaded' : 'not uploaded', md5_file($file));
    };
    $files = $_FILES;
    foreach ($files as $name => $file) {
        $files[$name]['tmp_name'] = $describeFile($file['tmp_name']);
    }

    $server = array_filter($_SERVER, static fn (string $name): bool => preg_match(
        '/^(HTTP_.*|CONTENT_.*|PHP_AUTH_.*|REDIRECT_HTTP_.*|REQUEST_(METHOD|URI|SCHEME)|QUERY_STRING|SCRIPT_(NAME|FILENAME)|DOCUMENT_ROOT|PHP_SELF|(ORIG_)?PATH_(INFO|TRANSLATED)|AUTH_TYPE|REMOTE_USER|HTTPS|SERVER_(NAME|PORT|PROTOCOL)|GATEWAY_INTERFACE)$/D',
        $name
    ) === 1, ARRAY_FILTER_USE_KEY);
    $server = str_replace($_SERVER['DOCUMENT_ROOT'], '/document-root', $server);
    ksort($server);
    $headers = getallheaders();
    ksort($headers);
    $input = (string) file_get_contents('php://input');

    header('Content-Type: application/json');
    echo json_encode($shorten([
        'get' => $_GET,
        'post' => $_POST,
        'cookie' => $_COOKIE,
        'files' => $files,
        'request' => $_REQUEST,
        'server' => $server,
        'input' => $input,
        'second_input' => file_get_contents('php://input') === $input,
        'headers' => $headers,
        'filter_input' => filter_input(INPUT_GET, 'a', FILTER_DEFAULT, FILTER_NULL_ON_FAILURE),
    ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
})();
