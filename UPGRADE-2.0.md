# Upgrade from 1.x to 2.0

## PHP version

PHP 8.3 or newer is required.

## Classes are grouped by role

`n5s\HttpCli\Client` doesn't move. Update the imports of the classes that did.

| 1.x | 2.0 |
| --- | --- |
| `n5s\HttpCli\RequestOptions` | `n5s\HttpCli\Request\RequestOptions` |
| `n5s\HttpCli\RequestOptionsBuilder` | `n5s\HttpCli\Request\RequestOptionsBuilder` |
| `n5s\HttpCli\Response` | `n5s\HttpCli\Response\Response` |
| `n5s\HttpCli\StaticFiles` | `n5s\HttpCli\DocumentRoot\StaticFiles` |
| `n5s\HttpCli\Guzzle\CliHandler` | `n5s\HttpCli\Bridge\Guzzle\CliHandler` |
| `n5s\HttpCli\Symfony\CliClient` | `n5s\HttpCli\Bridge\Symfony\CliClient` |
| `n5s\HttpCli\Symfony\CliResponse` | removed, see [Symfony HttpClient](#symfony-httpclient) |
| `n5s\HttpCli\WordPress\Cli` | `n5s\HttpCli\Bridge\WordPress\Cli` |
| `n5s\HttpCli\Guzzle\GuzzleToRequestOptionsAdapter` | removed, see [Guzzle](#guzzle) |
| `n5s\HttpCli\Symfony\SymfonyToRequestOptionsAdapter` | removed, see [Symfony HttpClient](#symfony-httpclient) |
| `n5s\HttpCli\WordPress\WordPressToRequestOptionsAdapter` | removed |
| `n5s\HttpCli\OptionsAdapterInterface` | removed |
| `n5s\HttpCli\UnsupportedFeatureException` | removed, an option that is not supported is ignored |
| `n5s\HttpCli\GlobalsHandler` | removed, see [Superglobals](#superglobals) |
| `n5s\HttpCli\InheritEnvGlobalsHandler` | removed, see [Superglobals](#superglobals) |

## PHP runs the script as a web server does

1.x ran the script on the command line, with superglobals and functions that imitated the ones of a web server. 2.0 runs it with the built-in server of PHP (`php -S`), for `Client::request()` and for the adapters. What the script gets, and what you get from it, is what PHP does with an HTTP request. Most of the changes below come from this.

PHP must be able to listen on `127.0.0.1`. Where it can't, two other servers need no port: `php-cgi`, or a PHP-FPM that already runs. They also give a script what the built-in server doesn't have, such as OPcache between the requests. See [Choosing the Server](README.md#choosing-the-server).

`symfony/http-foundation` is no longer required: add it to your own `composer.json` if you use it.

## Client

The constructor has changed. `file` is now `frontController`, `globalsHandler` is removed, and `phpExecutable` is a parameter of the server:

```php
// 1.x
$client = new Client('/path/to/your/app', 'index.php', $globalsHandler, '/usr/bin/php8.3', $staticFiles);

// 2.0
use n5s\HttpCli\Server\BuiltInServer;

$client = new Client(
    '/path/to/your/app',
    'index.php',
    $staticFiles,
    serverParams: ['APP_ENV' => 'test'],
    server: new BuiltInServer(
        phpExecutable: '/usr/bin/php8.3',
        phpOptions: ['-d', 'memory_limit=512M'],
        env: ['APP_ENV' => 'test'],
    ),
);
```

`serverParams` (entries of `$_SERVER`), `phpOptions` (arguments of the PHP binary) and `env` (environment variables of PHP) are new.

- An empty `documentRoot` throws an `InvalidArgumentException`. It was the current directory.
- A relative `documentRoot` is the one of the current directory when the client is created, no longer at each request.
- A `Client` can't be serialized.

`Client::send()` is new: it sends a `n5s\HttpCli\Request\Request` as it is.

The adapters run several requests at the same time. A client runs 6 PHP processes at once, and the other requests wait for their turn, which doesn't count in their timeout. The new parameter `maxHostConnections` changes this number.

## Superglobals

PHP fills them from the request. Instead of a `GlobalsHandler`:

| In your handler | In 2.0 |
| --- | --- |
| `$globals['_SERVER']` | `serverParams` of the client. A value is a string, `null` removes the entry. |
| `$globals['_ENV']` | `env` of the server, and `phpOptions: ['-d', 'variables_order=EGPCS']` when your ini has no `E` in `variables_order` |
| `$globals['_GET']`, `$globals['_POST']`, `$globals['_COOKIE']`, `$globals['_FILES']` | the options of the request |
| `new InheritEnvGlobalsHandler()` | `serverParams` with the variables that your application reads, such as `['APP_ENV' => getenv('APP_ENV')]`, and `variables_order` for `$_ENV`. Avoid `serverParams: getenv()`: `serverParams` wins over the request, so a variable such as `HTTPS` or `SERVER_NAME` would replace the value of the URL. |

- `$_ENV` has the whole environment of the process when `variables_order` contains `E`. It was always empty without a handler.
- `SERVER_PORT` is a string. `PATH_INFO` doesn't exist when the URL has none.
- `REQUEST_URI` and `QUERY_STRING` have the URL as you wrote it.
- `filter_input()` reads the request, but `INPUT_SERVER` only has `QUERY_STRING` and the headers with the built-in server: use `$_SERVER`.
- `HTTP_USER_AGENT`, `HTTP_ACCEPT`, `HTTP_ACCEPT_LANGUAGE` and `HTTP_ACCEPT_CHARSET` don't exist when you don't give these headers. They had the default values of Symfony.

## Sessions

- `$_SESSION` doesn't exist before `session_start()`. A script that reads the data of the `session()` option without this call has to add it, or use `phpOptions: ['-d', 'session.auto_start=1']`.
- `getSession()` gives back the data you gave when the script doesn't start a session. It was an empty array.
- An application that sets its own session handler, as Symfony does, keeps its session itself: `getSession()` gives back the data you gave, it was the content of `$_SESSION`. Send the cookie of the session with the next request instead.
- When the script puts in the session something that PHP can't store, such as a closure, `getSession()` gives back the data you gave. The response is a `500` only when the script has neither printed something nor set a status, it always was.
- PHP can't store a key that contains `|`: the script then gets an empty session, and `getErrorOutput()` has the warning.

## Errors

- `display_errors` is off, because PHP gives a `500` for a fatal error only in this case. The message is in `getErrorOutput()`, because `log_errors` is on. It was sometimes in the content. If your `phpOptions` or your script turn `display_errors` on, the status is a `200`, it was a `500`.
- The library has no exception handler any more: an uncaught exception gives an empty `500`, unless your application has a handler. The status that the script has set before is kept.
- When PHP can't start, takes too long or gives no valid response, the client throws a `n5s\HttpCli\Exception\TransportException`. For a timeout, it is a `TimeoutException`, a child of it. They replace `\Exception`, `RuntimeException` and `ProcessSignaledException`, and extend `RuntimeException`. Their `getErrorOutput()` has what the script had written to the error output.
- An invalid URL or method throws an `InvalidArgumentException`. The URL starts with `http://`, `https://` or `/`.
- A value that `json()` can't encode throws an `InvalidArgumentException`. It was a `JsonException`, which is now the previous one.

## Response

- `getProcess()` is removed. Use `getErrorOutput()` to debug. `isStarted()` told a script from a static file: check the headers or the content instead.
- `getHeaders()` has all the headers of PHP. `X-Powered-By` is there when `expose_php` is on (`phpOptions: ['-d', 'expose_php=0']` removes it), and the default type is written `Content-type`: compare the names without their case.
- The response of a `HEAD` request has no content.
- `getReasonPhrase()` and `getErrorOutput()` are new. `getSession()` can return `null` with `Client::send()` and with `PhpFpmServer`, never with `Client::request()` and the other servers.

The constructor has other parameters, in another order: `statusCode`, `headers`, `content`, `session`, `errorOutput`, `reasonPhrase`. Only the first three are required.

## Request options

- `maxRedirects()`, `extra()`, `extras()` and `RequestOptions::toArray()` are removed. The client never followed a redirect. The constructor of `RequestOptions` has lost `maxRedirects` and `extras` too: the parameters after them have another position, so give them by name.
- `RequestOptions::empty()` is removed: use `new RequestOptions()`.
- `basicAuth` and `bearerToken` can't be given together to the constructor of `RequestOptions`. The second one was ignored.
- `timeout(0)` means no limit. It was refused.
- The `session` property of `RequestOptions` is `null` when you don't call `session()`. It was an empty array. The script still gets an empty session.
- `formParams()` and `multipart()` fill `$_POST` and `$_FILES` for a `POST` only. For another method, read `php://input`. With a `GET`, `formParams()` filled the query string: use `query()`.
- The script gets strings from `formParams()`, `query()` and `cookies()`: `true` is `"1"`, `1.5` is `"1.5"`, `false` is an empty string in a cookie, and a `null` is left out of the form. PHP changes the names, `a.b` is `a_b`, and `tags[]` is an array, in a multipart body too.
- The `Content-Type` decides how PHP reads the body. If you give `application/json` with `formParams()`, `$_POST` is empty. A `body()` in `multipart/form-data` fills `$_POST` and `$_FILES`.
- A request without a body has no `Content-Type` any more, a `POST` neither. A `body()` only has the one you give, it was `application/x-www-form-urlencoded` by default.
- The arrays of `query()` are merged with the ones of the URL.
- The limits of your ini apply: `upload_max_filesize`, `max_file_uploads`, `max_input_vars` and `post_max_size`. With PHP 8.6, a body above `post_max_size` gives a `413`. Use `phpOptions` to raise them.
- The type of a file in `multipart()` comes from its extension, it was guessed from its contents. Give a `Content-Type` in the `headers` of the part to choose it.
- A part with an empty `filename` is an upload without a file (`UPLOAD_ERR_NO_FILE`). A name that ends with a backslash or has a NUL character is refused.
- `basicAuth()` wins over the user of the URL.
- The URL and the headers can't be larger than 80 KB together.

## What the script sees

- `PHP_SAPI` is `cli-server`. It was `cli`, and `php_sapi_name()` said `cgi-fcgi`. Some front controllers return `false` in this case to let the server send a static file: enable [static files](README.md#static-files).
- PHP reads `php-cli-server.ini` or `php.ini`, not `php-cli.ini`, and keeps the values that the command line forces to others: `max_execution_time`, `output_buffering`, `html_errors`, etc. For a long script, use `phpOptions: ['-d', 'max_execution_time=0']`.
- The working directory is the one of the script. It was the document root until 1.2.
- `STDIN`, `STDOUT` and `STDERR` don't exist. What the script writes to `php://stdout` is not in the response.
- `headers_sent()` can be true: once the script has printed more than its output buffer, it can't send a header.

## Which script runs

- `/a.php/b` runs `a.php`, with `/b` in `PATH_INFO`. It ran the front controller.
- The path is decoded: `/%61dmin/` runs `admin/index.php`. It ran the front controller.
- A path above the document root, or a directory whose `index.php` is a link that leaves it, gives a `404`. It ran the front controller.
- A script that can't be read gives a `403`. It was a `500`.
- With `StaticFiles`, `/docs/` gives `docs/index.html` when there is no `docs/index.php`. It ran the front controller.
- With `frontController: null` (`file: null` in 1.x), `/` runs `index.php`, and a path that names nothing gives a `404`. It threw a `RuntimeException`.

## Guzzle

`CliHandler` is now `final`.

- `requestAsync()` returns before the script has started. It runs while you wait for a promise, and several requests run at the same time. An exception of `on_stats` and an invalid `timeout` now reject the promise, the call threw them.
- Without a `timeout`, there is no limit, as in Guzzle. It was 60 seconds.
- A timeout is a `ConnectException` with Guzzle 7. With Guzzle 8, it is a `NetworkTimeoutException`, or a `ResponseTimeoutException` when the headers of the response were already there.
- `GuzzleToRequestOptionsAdapter` is removed. The handler sends the PSR-7 request as Guzzle has built it. If you call the handler yourself, without a `GuzzleHttp\Client`, options such as `json`, `form_params`, `query`, `headers`, `auth` and `cookies` do nothing: put them in the request.
- An option that is not supported is ignored. Some of them threw an `UnsupportedFeatureException`.
- The headers `Accept`, `Accept-Charset` and `Accept-Language` are no longer added to a request that has none.
- `multipart` fills `$_POST` and `$_FILES`, and `form_params` fills `$_POST` for a `POST` only. With another method, read `php://input`.
- Sessions are the ones of PHP, in files. They last as long as the client, when the request sends the cookie of the session.

## Symfony HttpClient

`CliClient` now does what the clients of Symfony do. It keeps its constructor and `withOptions()`. `create()` and `createFromClient()` are removed: use `new CliClient(new Client('/path/to/your/app'), $options)`. `CliResponse`, `CliChunk` and `SymfonyToRequestOptionsAdapter` are removed: use `Symfony\Contracts\HttpClient\ResponseInterface` and `ChunkInterface` instead.

- `request()` doesn't wait for the script any more, and several requests run at the same time. An error of the script or of the client is thrown when the response is read, no longer by `request()`. The invalid options still are.
- An unread response waits for the script when it is destroyed or when your process ends. A destroyed one also throws an exception for a `3xx`, a `4xx`, a `5xx` or an error. Call `getStatusCode()` or `cancel()` when you don't need the content.
- Redirects are followed on the same host and port, 20 at most. Set `max_redirects` to `0` to get the `3xx` response as before. The cookies that a redirect sets are sent with the next request.
- `timeout` is the time without any output of the script, and throws a `TimeoutExceptionInterface`. It was the limit of the whole request: this is now `max_duration`, which throws a `TransportExceptionInterface`. Without a `timeout`, the one of `default_socket_timeout` applies, 60 seconds most of the time.
- An option that Symfony doesn't know throws an `InvalidArgumentException`, no longer an `UnsupportedFeatureException`. The ones about the network are ignored.
- `on_progress` is called.
- A `multipart/form-data` body fills `$_POST` and `$_FILES`, and a form only fills `$_POST` for a `POST`.
- The sessions are the ones of PHP: they last from one request of the client to the next one if you send the session cookie back, and `session.use_strict_mode` applies.

## WordPress Requests

`Cli` is now `final`. `create()` and `createFromClient()` are removed: use `new Cli(new Client('/path/to/your/app'))`.

What the script gets is now what the cURL transport of Requests sends:

- An array of `data` is always sent as a form. It was sent as JSON with a `Content-Type: application/json` header: use `json_encode()`.
- `$_POST` is only filled for a `POST`. For a `PUT`, a `PATCH` or a `DELETE`, read `php://input`.
- The method is sent as it is written: `get` is not `GET`.
- The headers `Accept`, `Accept-Encoding`, `Connection` and `Content-Type` have the same default values. A header with an empty value is not sent.
- The user and the password of the URL are sent.

Options:

- `timeout` is at least one second, and `0` is one second too. The exception has the type `timeout`, it was `httpclient`.
- `blocking`: with `false`, the call waits for the end of the script, 60 seconds at most whatever the `timeout`, and the response is empty. The script was stopped after `timeout`, with an exception.
- `filename`: the transport returns the headers only. The body was after them, and Requests read it as headers too.
- An unknown option is ignored.
- `auth` and `cookies` only work through `Requests` or a `Session`, not when you call `Cli::request()` yourself.

`request_multiple()` runs the requests at the same time. `multiple.request.complete` is called when each one ends, so not in the order of the requests. If you call `Cli::request_multiple()` yourself, each request needs `url`, `headers`, `data` and `options`.

Hooks:

- `cli.before_send` gets one argument, `&$request`, a `n5s\HttpCli\Request\Request`. It was `&$url`, `&$method` and `&$requestOptions`. This object can't be changed, replace it: `$request = $request->withHeader('X-Name', 'value')`. To change an option such as `timeout`, use `cli.before_request`.
- `cli.after_send` gets a response whose content is cut by `max_bytes`, and empty with `filename`.
- An exception of a hook is thrown as it is. Some were wrapped in a `WpOrg\Requests\Exception`.

`Cli::test()` returns `true` for `ssl`. `Cli::setDefaultClient()` is new, the constructor doesn't need a client after it.
