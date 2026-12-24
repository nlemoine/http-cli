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

## Client

An empty `documentRoot` throws an `InvalidArgumentException`. It was the current directory.

`Client::send()` is new: it sends a `n5s\HttpCli\Request\Request` as it is, and runs the script with the built-in server of PHP. The constructor has three new parameters for it: `serverParams` (entries of `$_SERVER`), `env` (environment variables of PHP) and `phpOptions` (arguments of the PHP binary).

The adapters run several requests at the same time. A client runs 6 PHP processes at once, and the other requests wait for their turn, which doesn't count in their timeout. The new parameter `maxHostConnections` changes this number.

## Response

`getErrorOutput()` and `getReasonPhrase()` are new. `getSession()` can return `null`, when no session was given to the request. `getProcess()` throws a `LogicException` for a response of `Client::send()`.

The constructor has other parameters, in another order: `statusCode`, `headers`, `content`, `session`, `errorOutput`, `reasonPhrase`, `process`. Only the first three are required.

## Guzzle

`CliHandler` runs the scripts with the built-in server of PHP, and is now `final`.

- `requestAsync()` returns before the script has started. It runs while you wait for a promise, and several requests run at the same time. An exception of `on_stats` and an invalid `timeout` now reject the promise, the call threw them.
- Without a `timeout`, there is no limit, as in Guzzle. It was 60 seconds.
- A timeout is a `ConnectException` with Guzzle 7. With Guzzle 8, it is a `NetworkTimeoutException`, or a `ResponseTimeoutException` when the headers of the response were already there.
- `GuzzleToRequestOptionsAdapter` is removed. The handler sends the PSR-7 request as Guzzle has built it. If you call the handler yourself, without a `GuzzleHttp\Client`, options such as `json`, `form_params`, `query`, `headers`, `auth` and `cookies` do nothing: put them in the request.
- An option that is not supported is ignored. Some of them threw an `UnsupportedFeatureException`.
- The headers `Accept`, `Accept-Charset` and `Accept-Language` are no longer added to a request that has none.
- PHP reads the request itself. `multipart` fills `$_POST` and `$_FILES`, and `form_params` fills `$_POST` for a `POST` only. With another method, read `php://input`.
- The `globalsHandler` of the client is not called. Use its `serverParams` and `env` instead.
- Sessions are the ones of PHP, in files. They last as long as the client, when the request sends the cookie of the session.

## Symfony HttpClient

`CliClient` keeps its constructor, `create()`, `createFromClient()` and `withOptions()`. It now runs the script with the built-in server of PHP, and does what the clients of Symfony do. `CliResponse`, `CliChunk` and `SymfonyToRequestOptionsAdapter` are removed: use `Symfony\Contracts\HttpClient\ResponseInterface` and `ChunkInterface` instead.

- `request()` doesn't wait for the script any more, and several requests run at the same time. An error of the script or of the client is thrown when the response is read, no longer by `request()`. The invalid options still are.
- An unread response waits for the script when it is destroyed or when your process ends. A destroyed one also throws an exception for a `3xx`, a `4xx`, a `5xx` or an error. Call `getStatusCode()` or `cancel()` when you don't need the content.
- Redirects are followed on the same host and port, 20 at most. Set `max_redirects` to `0` to get the `3xx` response as before. The cookies that a redirect sets are sent with the next request.
- `timeout` is the time without any output of the script, and throws a `TimeoutExceptionInterface`. It was the limit of the whole request: this is now `max_duration`, which throws a `TransportExceptionInterface`. Without a `timeout`, the one of `default_socket_timeout` applies, 60 seconds most of the time.
- An option that Symfony doesn't know throws an `InvalidArgumentException`, no longer an `UnsupportedFeatureException`. The ones about the network are ignored.
- `on_progress` is called.
- PHP reads the body itself. `multipart/form-data` fills `$_POST` and `$_FILES`, and a form only fills `$_POST` for a `POST`.
- The sessions are the ones of PHP: they last from one request of the client to the next one if you send the session cookie back, and `session.use_strict_mode` applies.
- The response of a `HEAD` request has no content.
- A path that matches no file gives a `404` when the client has no `file`.

## WordPress Requests

The transport sends the request that Requests has made, and PHP reads it. The script runs with the built-in server of PHP, see `Client::send()`.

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
- `cli.after_send` gets a response whose `getProcess()` throws a `LogicException`. Its content is cut by `max_bytes`, and empty with `filename`.
- An exception of a hook is thrown as it is. Some were wrapped in a `WpOrg\Requests\Exception`.

`Cli::test()` returns `true` for `ssl`. `Cli::setDefaultClient()` is new, the constructor doesn't need a client after it.
