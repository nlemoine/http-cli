# HTTP CLI

[![Latest Version](https://img.shields.io/github/release/nlemoine/http-cli.svg?style=flat-square)](https://github.com/nlemoine/http-cli/releases)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](https://github.com/nlemoine/http-cli/blob/main/LICENSE)
[![Build Status](https://img.shields.io/github/actions/workflow/status/nlemoine/http-cli/qa.yml?style=flat-square&branch=main)](https://github.com/nlemoine/http-cli/actions/workflows/qa.yml?query=branch%3Amain++)
[![Code Coverage](https://img.shields.io/codecov/c/github/nlemoine/http-cli/main?style=flat-square)](https://app.codecov.io/gh/nlemoine/http-cli/)
[![Total Downloads](https://img.shields.io/packagist/dt/n5s/http-cli.svg?style=flat-square)](https://packagist.org/packages/n5s/http-cli/stats)

Serverless HTTP client - make requests to PHP scripts on the CLI.

This library lets you make HTTP requests to PHP applications without running a web server. Instead of Apache or nginx, it executes your PHP scripts directly via the command line while emulating the full HTTP environment (`$_GET`, `$_POST`, `$_SERVER`, `$_SESSION`, headers, cookies, etc.).

Perfect for testing, CI pipelines, unreleased deployment or any scenario where spinning up a web server is overkill or not possible.

## Installation

```bash
composer require n5s/http-cli
```

## Usage

```php
use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;

$client = new Client('/path/to/your/app');

// Simple GET request
$response = $client->request('GET', 'https://example.com/api/users');
echo $response->getContent();

// POST with JSON
$response = $client->request('POST', '/api/users',
    RequestOptions::create()
        ->json(['name' => 'John', 'email' => 'john@example.com'])
        ->build()
);

// POST with form data
$response = $client->request('POST', '/login',
    RequestOptions::create()
        ->formParams(['username' => 'admin', 'password' => 'secret'])
        ->build()
);
```

## How It Works

When you make a request, the library:

1. Spawns a PHP CLI process targeting your script
2. Injects a bootstrap that populates `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$_SERVER`, `$_ENV`, `$_REQUEST` and `$_SESSION`
3. Provides polyfills for specific HTTP context functions: `header()`, `headers_sent()`, `http_response_code()`, etc.
4. Captures the output and headers, returning a `Response` object

Your PHP scripts run exactly as they would under a web server, but without one.

## Framework Adapters

Use your favorite HTTP client library - just swap in our handler.

### Guzzle

```bash
composer require guzzlehttp/guzzle
```

Guzzle 7.10+ and 8.x are supported.

```php
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use n5s\HttpCli\Client as CliClient;
use n5s\HttpCli\Bridge\Guzzle\CliHandler;

$cliClient = new CliClient('/path/to/your/app');
$handler = new CliHandler($cliClient);

$client = new Client([
    'handler' => HandlerStack::create($handler),
]);

// Use Guzzle as normal
$response = $client->get('/api/users');
$response = $client->post('/api/users', [
    'json' => ['name' => 'John'],
]);
```

`requestAsync()`, `Pool` and `GuzzleHttp\Promise\Utils` run the scripts at the same time, one PHP process for each request, up to the [limit](#requests-at-the-same-time) of the client:

```php
use GuzzleHttp\Promise\Utils;

$responses = Utils::unwrap([
    'users' => $client->requestAsync('GET', '/api/users'),
    'posts' => $client->requestAsync('GET', '/api/posts'),
]);
```

As with the cURL handler of Guzzle, the requests only start and progress while you wait for one of them. Wait for the promises you create, or `cancel()` them, which stops PHP. PHP gives up a large response that nobody reads for ten seconds, and its request fails.

The script runs with the built-in server of PHP, and the handler gets the request as Guzzle has built it. The `globalsHandler` of the client is not called: use its `serverParams` and `env` instead.

A `timeout` throws what Guzzle throws over HTTP: a `ConnectException` with Guzzle 7. With Guzzle 8, it is a `NetworkTimeoutException` before the headers of the response, and a `ResponseTimeoutException` after them. A `ConnectException` then means that the script has not run, because PHP could not start. With Guzzle 8, a failure that carries a response (such as an exception thrown in `on_headers`) is a `ResponseException`: catch that class to call `getResponse()`.

### Symfony HttpClient

```bash
composer require symfony/http-client
```

```php
use n5s\HttpCli\Bridge\Symfony\CliClient;
use n5s\HttpCli\Client;

$cliClient = new Client('/path/to/your/app');
$client = new CliClient($cliClient, ['base_uri' => 'http://localhost']);

// Use Symfony HttpClient as normal
$response = $client->request('GET', '/api/users');
$data = $response->toArray();
```

The client behaves as the ones of Symfony: `request()` doesn't wait for the script, several requests run at the same time, and the errors come when the response is read. The body comes in one chunk, once the script is over. PHP reads the request itself, with its built-in server: a form or a `multipart/form-data` body fills `$_POST` and `$_FILES`.

### WordPress Requests

```bash
composer require rmccue/requests
```

```php
use WpOrg\Requests\Requests;
use n5s\HttpCli\Bridge\WordPress\Cli;
use n5s\HttpCli\Client;

$cliClient = new Client('/path/to/your/app');

// Use WordPress Requests as normal
$response = Requests::get('http://localhost/api/users', [], [
    'transport' => new Cli($cliClient),
]);
```

Requests can also create the transport itself, from the name of the class. Give it the client first:

```php
Cli::setDefaultClient($cliClient);

$response = Requests::get('http://localhost/api/users', [], [
    'transport' => Cli::class,
]);
```

`Requests::add_transport(Cli::class)` works too, but Requests takes the first transport that can be used, and its own ones come first.

In WordPress, use the hook that runs before each request, after `Cli::setDefaultClient()`:

```php
add_action('requests-requests.before_request', function (&$url, &$headers, &$data, &$type, &$options) {
    $options['transport'] = Cli::class;
}, 10, 5);
```

## Request Options

Build requests with a fluent API:

```php
use n5s\HttpCli\Request\RequestOptions;

$options = RequestOptions::create()
    // Body
    ->json(['key' => 'value'])           // JSON payload
    ->formParams(['field' => 'value'])   // Form data (application/x-www-form-urlencoded)
    ->body('raw content')                // Raw body
    ->multipart([                        // Multipart form data
        ['name' => 'file', 'contents' => 'data', 'filename' => 'test.txt'],
    ])

    // Headers & Auth
    ->headers(['X-Custom' => 'value'])   // Or a list of values, when the name repeats
    ->basicAuth('user', 'pass')
    ->bearerToken('token')
    ->cookies(['session' => 'abc123'])

    // Other
    ->query(['page' => 1, 'limit' => 10])
    ->timeout(30.0)
    ->build();

$response = $client->request('POST', '/api/endpoint', $options);
```

## Response

```php
$response = $client->request('GET', '/api/users');

$response->getStatusCode();  // 200
$response->getHeaders();     // ['Content-Type: application/json', ...]
$response->getContent();     // Response body as string
$response->getSession();     // Session data array
$response->getProcess();     // Symfony Process instance (for debugging)
```

## Configuration

```php
$client = new Client(
    documentRoot: '/path/to/your/app',   // Required: your app's root directory
    file: 'index.php',                   // Entry point inside documentRoot (default: index.php)
    globalsHandler: null,                // GlobalsHandler to customize superglobals
    phpExecutable: null,                 // PHP binary path (auto-detected)
    staticFiles: null,                   // StaticFiles to serve the files that aren't PHP scripts
    maxHostConnections: 6,               // Requests that can run at the same time
);
```

### Requests at the Same Time

With Guzzle, Symfony HttpClient and WordPress Requests, a client runs 6 PHP processes at once by default. The other requests wait for their turn, in the order they were started. The wait doesn't count in the timeouts, so you can start as many requests as you want.

Raise `maxHostConnections` when your scripts spend their time waiting (for a database or another site), or when your machine has more than 6 processors. Raise it too when your scripts wait for each other: with a limit of 6, 7 scripts that need each other reach their timeout. Lower it on a small machine, or when your host limits the number of processes. The limit is the one of a `Client`: two clients run up to 12 processes.

No option limits the wait itself. A synchronous request waits for all the ones you have started before it, and scripts that never end block the next requests: give a `timeout` to Guzzle, which has none by default. With Symfony HttpClient, a response that waits follows the `timeout` of the ones that run when it is longer than its own.

### Globals Handler

By default, the child PHP process receives a clean set of superglobals built from the HTTP request only. `$_ENV` is empty, whatever `variables_order` the PHP binary uses. The environment variables of the parent process are still readable with `getenv()`. If your application depends on environment variables from the parent process (e.g. `APP_ENV`, `DATABASE_URL`), you can use the built-in `InheritEnvGlobalsHandler`:

```php
use n5s\HttpCli\Client;
use n5s\HttpCli\InheritEnvGlobalsHandler;

$client = new Client(
    documentRoot: '/path/to/your/app',
    globalsHandler: new InheritEnvGlobalsHandler(),
);
```

This merges the parent's `$_SERVER` and `$_ENV` arrays into the child process. It copies these arrays, not `getenv()`: when the parent runs with `variables_order=GPCS` (the value of the `php.ini` files PHP ships), its `$_ENV` only holds what code put there, a Dotenv loader or PHPUnit `<env>` for example, while `$_SERVER` holds the whole environment in CLI. Request-specific variables take precedence over inherited ones. Variables that describe a request, such as `HTTP_*`, `PHP_AUTH_*`, `HTTPS` or `REMOTE_ADDR`, are never inherited: when the parent process is itself handling a request, under PHP-FPM for example, its headers and credentials don't reach the script.

You can also implement the `GlobalsHandler` interface to customize superglobals however you need. The script gets the arrays as the handler leaves them, and only the keys shown in the interface: other keys added to the array are ignored. `$_REQUEST` is the exception: the script's PHP process builds it from `$_GET`, `$_POST` and `$_COOKIE` with its own `request_order`, unless the handler changes `_REQUEST` itself.

```php
use n5s\HttpCli\GlobalsHandler;

final class MyGlobalsHandler implements GlobalsHandler
{
    public function handle(array &$globals): void
    {
        $globals['_SERVER']['APP_ENV'] = 'testing';
        $globals['_ENV']['CUSTOM_VAR'] = 'value';
    }
}
```

### Static Files

By default, only PHP scripts are handled: a request for `/assets/app.css` runs `file`, like any path that isn't the one of a PHP script. Pass a `StaticFiles` to serve the files of the document root as a web server does, before the request reaches the front controller:

```php
use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;

$client = new Client(
    documentRoot: '/path/to/your/app/public',
    staticFiles: new StaticFiles(),
);

$response = $client->request('GET', '/assets/app.css');
$response->getHeaders(); // ['Content-Type: text/css; charset=UTF-8', 'Content-Length: 1234', 'Last-Modified: ...']
```

The client answers these requests itself, PHP is not started. Only `GET` and `HEAD` requests are concerned. Everything that isn't served (a file that doesn't exist, another method, a file refused by the rules below) goes to `file`, exactly as it does without `StaticFiles`.

Not every file of the document root is served:

- Only the extensions listed in `StaticFiles::DEFAULT_CONTENT_TYPES` are served (HTML, CSS, JavaScript, JSON, images, fonts, audio and video). It is an allow list, so a `.php.bak`, `.sql` or `.yaml` file is never sent. Pass your own `contentTypes` to change it, `php` can't be one of them.
- Hidden files and directories (a name starting with a dot) are never served, except `.well-known`.
- Names are compared byte for byte, as on a case-sensitive filesystem. `/assets/APP.CSS` is not served for `assets/app.css`, on macOS and Windows either.
- A symbolic link is followed only when the file it leads to is inside the document root. If your links lead elsewhere (`public/bundles` to `vendor/`, a shared uploads directory), list these directories in `allowedRoots`. The file a link leads to must pass the rules above too.

```php
$staticFiles = new StaticFiles(
    allowedRoots: ['/path/to/your/app'],
    contentTypes: StaticFiles::DEFAULT_CONTENT_TYPES + [
        'md' => 'text/markdown; charset=UTF-8',
    ],
);
```

Keep `allowedRoots` as narrow as you can: a symbolic link placed in the document root can reach any file of these directories that has a served extension. Give absolute paths, written with the case the directories have on disk. A directory that doesn't exist throws a `RuntimeException` on every `GET` or `HEAD` request that isn't for a script, so that the mistake doesn't go unnoticed.

## Adapter Options Support

### Guzzle

| Option | Supported |
|--------|-----------|
| `timeout` | ✅ for the whole request, no limit by default, as in Guzzle |
| `read_timeout` | ✅ only with `stream` |
| `delay` | ✅ |
| `headers` | ✅ |
| `query` | ✅ |
| `body` | ✅ |
| `json` | ✅ |
| `form_params` | ✅ |
| `multipart` | ✅ |
| `auth` | ✅ basic only |
| `cookies` | ✅ |
| `allow_redirects` | ✅ |
| `http_errors` | ✅ |
| `decode_content` | ✅ `gzip` and `deflate` |
| `version` | ✅ `1.0` and `1.1`, the script always gets `HTTP/1.1` |
| `sink` | ✅ written while the script runs, left as it is when the response can't have a body (`HEAD`, `204`, `304`) |
| `stream` | ✅ but the promise resolves when the whole body is there |
| `on_headers` | ✅ (callback) |
| `on_stats` | ✅ (callback) |
| `progress` | ✅ (callback) called when the body arrives, not while the request is sent |
| `connect_timeout` | ❌ ignored |
| `verify` | ❌ ignored |
| `cert` | ❌ ignored |
| `proxy` | ❌ ignored |
| `ssl_key` | ❌ ignored |
| `curl` | ❌ ignored |
| `debug` | ❌ ignored |

Any other option is ignored too.

### Symfony HttpClient

| Option | Supported |
|--------|-----------|
| `base_uri` | ✅ |
| `query` | ✅ |
| `headers` | ✅ |
| `auth_basic` | ✅ |
| `auth_bearer` | ✅ |
| `body` | ✅ |
| `json` | ✅ |
| `user_data` | ✅ |
| `buffer` | ✅ |
| `timeout` | ✅ seconds without any output of the script |
| `max_duration` | ✅ redirects included, without the wait for a free PHP process |
| `max_redirects` | ✅ on the same host only, see [Behavioral Differences](#behavioral-differences) |
| `on_progress` | ✅ called when the response is complete, not while the script runs |
| `auth_ntlm` | ❌ refused |
| `http_version`, `extra` | ❌ ignored |
| `proxy`, `no_proxy`, `resolve`, `bindto` | ❌ ignored |
| `verify_peer`, `verify_host`, `cafile`, and the other options of TLS | ❌ ignored |

An unknown option throws an `InvalidArgumentException`.

### WordPress Requests

| Option | Supported |
|--------|-----------|
| `timeout` | ✅ at least one second, as with cURL |
| `useragent` | ✅ |
| `redirects` | ✅ |
| `follow_redirects` | ✅ |
| `auth` | ✅ also in `request_multiple()`, where the cURL transport doesn't send it |
| `cookies` | ✅ |
| `data_format` | ✅ |
| `filename` | ✅ |
| `max_bytes` | ✅ |
| `blocking` | ✅ `false` waits for the end of the script, see [below](#behavioral-differences) |
| `hooks` | ✅ see below |
| `complete` | ✅ |
| `connect_timeout` | ❌ ignored |
| `protocol_version` | ❌ ignored |
| `proxy` | ❌ ignored |
| `verify` | ❌ ignored |
| `verifyname` | ❌ ignored |

The requests of `Requests::request_multiple()` run at the same time, each one with its own PHP, up to the [limit](#requests-at-the-same-time) of the client. PHP gives up a large response that nobody reads for ten seconds: a `complete` callback or a hook that takes longer can make the other requests fail.

The hooks of Requests work, except the ones of its own transports: from `curl.*` and `fsockopen.*`, only `fsockopen.after_headers` is called. The transport has its own hooks:

| Hook | Arguments |
|------|-----------|
| `cli.before_request` | `&$url`, `&$headers`, `&$data`, `&$options` |
| `cli.before_send` | `&$request`, the `n5s\HttpCli\Request\Request` to send |
| `cli.after_send` | `$response`, a `n5s\HttpCli\Response\Response`. Its `getErrorOutput()` has the messages of `error_log()`. |
| `cli.after_request` | `&$headers`, the whole response as a string, and `&$info` |

## Limitations

Running PHP scripts via CLI instead of a web server comes with inherent limitations:

### Not Supported

| Feature | Reason |
|---------|--------|
| Persistent connections | Each request spawns a new PHP process |
| Keep-alive | No connection reuse between requests |
| HTTP/2, HTTP/3 | CLI execution doesn't use HTTP protocol |
| WebSockets | Requires persistent connection |
| Server-Sent Events | Requires streaming connection |
| Real SSL/TLS | No actual HTTPS handshake (URLs are parsed, not connected) |
| Output streaming | Response is captured after script completes. With Guzzle, `sink`, `on_headers` and `progress` get it while the script runs |
| `fastcgi_finish_request()` | FPM-specific function |
| APCu user cache | Not shared between CLI processes |
| OPcache benefits | Each process starts fresh |

### Behavioral Differences

With Guzzle, Symfony HttpClient and WordPress Requests, PHP itself reads the request and sends the response, through its built-in server. The lines below about forms, uploads, cookies, sessions, `Content-Type`, `php://input` and `filter_input()` are for `Client::request()`.

- **Script resolution**: The path of the URL decides which script runs:
    - `/page.php`, or `/page.php/`, runs this file of the document root.
    - `/admin/` runs `admin/index.php` if there is one, even when your front controller has a route for `/admin/`.
    - Any other path runs `file`, `/` and `/admin` included, unless it is a static file and [static files](#static-files) are enabled.

    The script must be a file inside the document root, symbolic links included. Otherwise, or if it doesn't exist, the client returns a `404` without starting PHP, and `getProcess()` returns a process that was never started. The `index.php` of a directory is the exception: `file` gets the request instead.
- **Host**: The host of the URL only fills `$_SERVER`, every request is answered from your document root. When the HTTP client follows a redirect to another site, that site is never contacted, your document root answers instead. Guzzle and WordPress Requests follow redirects, and so do Symfony's `HttpBrowser` and decorators such as `NoPrivateNetworkHttpClient`.
- **WordPress Requests without `blocking`**: With `'blocking' => false`, as WordPress does for `wp-cron.php`, Requests doesn't want the response. The script still runs to its end before the call returns, because PHP stops with the request. The `timeout` option is ignored, the limit is 60 seconds. If the script fails or takes longer, the caller is not told. An exception is only thrown when PHP can't start or refuses the request.
- **Many requests at once**: A client runs `maxHostConnections` PHP processes at the same time, 6 by default, and the other requests [wait for their turn](#requests-at-the-same-time). This wait doesn't count in `timeout`, nor in the `max_duration` of Symfony HttpClient. The clients that use cURL count it. The request that follows a redirect or a retry waits for its turn again. A request whose callback runs (`on_headers` of Guzzle for example) doesn't count in the limit, so the callback can send other requests.
- **Redirects with Symfony HttpClient**: They are followed on the same host only. `http` and `https` with their default ports are the same host, another port or a subdomain such as `www.` is not. The other redirects are not followed: the response is the `3xx` one, and `getInfo('redirect_url')` gives the target.
- **Responses of Symfony HttpClient**: `stream()` gives nothing before the end of the script, and the whole body is kept in memory, even with `'buffer' => false`. If the script fails after its headers, you get the exception but not the status. A response that is destroyed without being read waits for the end of the script, not only for its headers. The ones you still have when your process ends are waited for too. Call `cancel()` to stop PHP.
- **Large responses of Symfony HttpClient**: PHP gives up a large response that nobody reads for ten seconds, and the response throws a `TransportExceptionInterface`. Reading any response of the client is enough to receive the others.
- **Fatal errors**: A script that ends with a fatal error (memory exhausted, syntax error, etc.) returns a `500`, even when `display_errors` is on, where PHP under a web server keeps the `200`. If the script had already set another status, it is kept, except after an uncaught exception, which always returns a `500`.
- **Shutdown functions and destructors**: A fatal error there returns a `500` too, and a status or a header set there is kept, even if the script has already printed something. A fatal error in an output callback is only detected if the script flushes the buffer itself, not if PHP does it after the destructors. `exit(255)` in a destructor returns a `500`, because it looks like a fatal error.
- **`Content-Type`**: The client only sees a type sent with `header()`. When PHP sets it internally, as `SoapServer` does, that type is lost and the response says `text/html`. In this case, send it from the script too: `header('Content-Type: text/xml; charset=utf-8')`.
- **Static files**: Images, fonts, CSS and JS are not served unless you enable [static files](#static-files). The whole file is read in memory, except for a `HEAD` request. Conditional requests (`If-Modified-Since`) and `Range` requests are not handled: the response is always a `200` with the whole file. A directory is not resolved to its `index.html`.
- **Performance**: Process spawning overhead, but no DNS resolution, TCP/SSL handshake, or network latency
- **`$_SERVER` values**: Some values like `SERVER_SOFTWARE` will differ from Apache/nginx
- **Forms**: A body given as a string fills `$_POST` for a `POST` with a `Content-Type: application/x-www-form-urlencoded` header only, as PHP does, and `php://input` has it too. PHP's `post_max_size` is not applied. `formParams()` is different: it also fills `$_POST` for a `PUT`, a `PATCH` or a `DELETE`, and `php://input` stays empty.
- **File uploads**: Multipart parts with a `filename` are written to temp files and populated in `$_FILES`. `is_uploaded_file()` and `move_uploaded_file()` accept these files, and only these, so frameworks can handle them as usual. A part name such as `files[]` is not expanded into nested arrays as a web server would. A body already encoded as `multipart/form-data` is not parsed: the script only finds it in `php://input`, `$_POST` and `$_FILES` stay empty.
- **Cookies**: `setcookie()` and `setrawcookie()` do what PHP does: same `Set-Cookie` header, and same errors for the names, values and options it refuses, which depend on your PHP version. The messages for a missing argument or a wrong type are a bit different. The script can still call them after it has printed something, like `header()`.
- **Cookies of the request**: A `Cookie` header and the `cookies()` option both fill `$_COOKIE` and `HTTP_COOKIE`. The header is read as PHP does. Give the values of `cookies()` without encoding them, the library does it. When both have a cookie with the same name, the script gets the one of `cookies()`.
- **Session handling**: Works but uses an in-memory handler, not file-based persistence. If the session contains an enum that your process can't autoload, `getSession()` returns an empty array.
- **Session headers**: The session cookie and the cache headers (`session_cache_limiter()`) are those PHP sends, with the name and the parameters of your configuration. As with PHP, there is no session cookie in the response when the request already sent its ID. PHP sends it anyway when the script gives this same ID to `session_id()`, the library does not. Any ID sent in the request is accepted, even with `session.use_strict_mode`, because the session data comes from your code. If the script installs its own handler with `session_set_save_handler()`, the headers are sent when the session starts, but the cookie is not sent again if the script closes the session then starts it again with the same ID.
- **`php://input`**: Custom stream wrapper provides the request body
- **`filter_input()`**: `filter_input()`, `filter_input_array()` and `filter_has_var()` read what the PHP CLI process itself received, not the superglobals the library sets. They find nothing for `INPUT_GET`, `INPUT_POST` and `INPUT_COOKIE`, the process environment for `INPUT_ENV` when `variables_order` contains `E`, and the CLI's own values for `INPUT_SERVER`. Read the superglobals instead.

## License

MIT
