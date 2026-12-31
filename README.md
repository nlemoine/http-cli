# HTTP CLI

[![Latest Version](https://img.shields.io/github/release/nlemoine/http-cli.svg?style=flat-square)](https://github.com/nlemoine/http-cli/releases)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](https://github.com/nlemoine/http-cli/blob/main/LICENSE)
[![Build Status](https://img.shields.io/github/actions/workflow/status/nlemoine/http-cli/qa.yml?style=flat-square&branch=main)](https://github.com/nlemoine/http-cli/actions/workflows/qa.yml?query=branch%3Amain++)
[![Code Coverage](https://img.shields.io/codecov/c/github/nlemoine/http-cli/main?style=flat-square)](https://app.codecov.io/gh/nlemoine/http-cli/)
[![Total Downloads](https://img.shields.io/packagist/dt/n5s/http-cli.svg?style=flat-square)](https://packagist.org/packages/n5s/http-cli/stats)

Make HTTP requests to PHP applications without a web server.

There is no Apache or nginx to install, configure or start: PHP runs your script for the time of the request, and reads the request itself (`$_GET`, `$_POST`, `$_FILES`, `$_SERVER`, sessions, headers, cookies, etc.).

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

1. Finds the script that the URL names in your document root, or takes your front controller
2. Starts the built-in server of PHP (`php -S`) on a free port of `127.0.0.1`, for this request only
3. Sends the request to it: PHP fills the superglobals, parses the forms and the uploads, and runs your script as it does behind a web server
4. Reads the response, stops PHP and gives you a `Response` object

Another program of the machine that connects to this port gets a `403`. `php-cgi` can replace the built-in server, without any port, and so can a PHP-FPM that already runs: see [Choosing the Server](#choosing-the-server). You can also give an [order of preference](#order-of-preference).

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
use n5s\HttpCli\Client as HttpCliClient;
use n5s\HttpCli\Bridge\Guzzle\CliHandler;

$httpCliClient = new HttpCliClient('/path/to/your/app');
$handler = new CliHandler($httpCliClient);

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

A `timeout` throws what Guzzle throws over HTTP: a `ConnectException` with Guzzle 7. With Guzzle 8, it is a `NetworkTimeoutException` before the headers of the response, and a `ResponseTimeoutException` after them. A `ConnectException` then means that the script has not run, because PHP could not start. With Guzzle 8, a failure that carries a response (such as an exception thrown in `on_headers`) is a `ResponseException`: catch that class to call `getResponse()`.

### Symfony HttpClient

```bash
composer require symfony/http-client
```

Symfony HttpClient 7.4.24+ and 8.1.12+ are supported.

```php
use n5s\HttpCli\Bridge\Symfony\CliClient;
use n5s\HttpCli\Client;

$httpCliClient = new Client('/path/to/your/app');
$client = new CliClient($httpCliClient, ['base_uri' => 'http://localhost']);

// Use Symfony HttpClient as normal
$response = $client->request('GET', '/api/users');
$data = $response->toArray();
```

The client behaves as the ones of Symfony: `request()` doesn't wait for the script, several requests run at the same time, and the errors come when the response is read. The body comes in one chunk, once the script is over.

### WordPress Requests

```bash
composer require rmccue/requests
```

Requests 2.0.1+ is supported.

```php
use WpOrg\Requests\Requests;
use n5s\HttpCli\Bridge\WordPress\Cli;
use n5s\HttpCli\Client;

$httpCliClient = new Client('/path/to/your/app');

// Use WordPress Requests as normal
$response = Requests::get('http://localhost/api/users', [], [
    'transport' => new Cli($httpCliClient),
]);
```

Requests can also create the transport itself, from the name of the class. Give it the client first:

```php
Cli::setDefaultClient($httpCliClient);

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
    ->session(['user_id' => 42])         // What session_start() finds, see Sessions
    ->timeout(30.0)                      // Seconds for the whole request, 60 by default, 0 for no limit
    ->build();

$response = $client->request('POST', '/api/endpoint', $options);
```

`header()`, `userAgent()`, `cookie()` and `queryParam()` add a single value. A request has one body: `json()`, `formParams()`, `body()` and `multipart()` replace each other. So do `basicAuth()` and `bearerToken()`.

The options are turned into an HTTP request, and PHP reads it as any other:

- The script gets strings: `true` is `"1"`, `false` is `"0"` in a form or a query and `""` in a cookie. `null` and empty arrays are left out.
- `$_POST` and `$_FILES` are filled for a `POST` only. For a `PUT`, a `PATCH` or a `DELETE`, read `php://input`.
- The limits of your `php.ini` apply: `post_max_size`, `upload_max_filesize`, `max_input_vars`, etc.
- The type of a file in `multipart()` comes from its extension, not from its contents, as with a browser. It is `application/octet-stream` when the extension is unknown. To send another one, add `'headers' => ['Content-Type' => 'image/png']` to the part.
- A header that you set wins over the one the library would send. With another `Content-Type`, PHP doesn't read a form as a form.
- When the `Cookie` header and `cookies()` have the same name, the script gets the value of `cookies()`.

A request that PHP would refuse, such as an invalid URL or method, throws an `InvalidArgumentException`, and so does an option that can't be sent, such as text in `json()` that isn't in UTF-8. When there is no valid response, `request()` throws a `TransportException`. It is a `TimeoutException` when the time is over, and a `ConnectException` when PHP could not start or be reached: the script has not run then, so you can send the request again. The three of them are in `n5s\HttpCli\Exception`, and their `getErrorOutput()` has what the script had written to the error output.

### Sessions

The script finds what `session()` gives when it calls `session_start()`, whatever the ID of the request, and `getSession()` gives back what it leaves there:

```php
$login = $client->request('POST', '/login', $options);

$response = $client->request('GET', '/account',
    RequestOptions::create()
        ->session($login->getSession())
        ->build()
);
```

An object of the session is a `__PHP_Incomplete_Class` for you, and the object again for the next script. To read an enum, PHP loads the class that the session names in your process, with your autoloaders. When it can't, it reads nothing of the session: `getSession()` gives an empty array.

An application can set its own session handler, as Symfony does. It then keeps its session itself: `session()` is not read, and `getSession()` gives back what you gave. Send the cookie of the session with the next request, as a browser does. The sessions that PHP stores last as long as the server.

`PhpFpmServer` can't do this: PHP-FPM keeps the sessions itself, a request with `session()` throws an `InvalidArgumentException`, and `getSession()` returns `null`. See [Using a Running PHP-FPM](#using-a-running-php-fpm).

The adapters have no such option: PHP keeps the sessions as usual, and the script finds its session again when the request sends the cookie back.

### Sending a Request As It Is

`request()` builds an HTTP request from the options. `send()` takes the request itself, and adds nothing to it. It can also give you the response while the script runs, for a large file for example:

```php
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;

$file = fopen('/tmp/export.csv', 'w');

$response = $client->send(
    new Request('POST', '/export', [['Content-Type', 'application/json']], '{"year":2026}'),
    new TransferOptions(
        timeout: 0,          // Seconds for the whole request, 60 by default, 0 for no limit
        idleTimeout: 30.0,   // Seconds without anything sent or received, no limit by default
        onHeaders: function (int $statusCode, array $headers, string $reasonPhrase): void {
            // Before the first part of the body
        },
        onBody: function (string $data) use ($file): void {
            fwrite($file, $data);
        },
    ),
);
```

The headers are a list of `[name, value]`, so a name can repeat. The body is a string or a stream. With `onBody`, `getContent()` is empty. PHP gives up a large response when a callback takes more than ten seconds.

`send()` leaves the sessions to PHP, as the adapters do. The `session` of `TransferOptions` does what [`session()`](#sessions) does.

## Response

```php
$response = $client->request('GET', '/api/users');

$response->getStatusCode();   // 200
$response->getReasonPhrase(); // 'OK'
$response->getHeaders();      // ['Content-Type: application/json', ...]
$response->getContent();      // Response body as string
$response->getSession();      // Session data array, null with PhpFpmServer
$response->getErrorOutput();  // What PHP and the script wrote to the error output, such as the message of a fatal error
```

With an [adapter](#framework-adapters), the error output is not in the response of your HTTP client, but you can still get it:

| Adapter | With a response | Without a valid response |
|---------|-----------------|--------------------------|
| Guzzle | `getHandlerStat('error_output')` of the `TransferStats` that `on_stats` gets | The same one |
| Symfony HttpClient | `getInfo('debug')`, each line after `* `, with the ones of the redirects | `getErrorOutput()` of the `TransportException` of this library, among the previous exceptions, when `max_duration` is reached or PHP can't start. There is nothing after an idle `timeout` |
| WordPress Requests | `getErrorOutput()` of the response that the [`cli.after_send`](#wordpress-requests-1) hook gets | `getErrorOutput()` of the exception that `getData()` gives |

## Configuration

```php
use n5s\HttpCli\Client;
use n5s\HttpCli\Server\BuiltInServer;

$client = new Client(
    documentRoot: '/path/to/your/app',   // Required: your app's root directory
    frontController: 'index.php',        // Script of the URLs that name none, inside documentRoot (default: index.php)
    staticFiles: null,                   // StaticFiles to serve the files that aren't PHP scripts
    serverParams: [],                    // Entries of $_SERVER, as strings, null removes one
    server: new BuiltInServer(           // What runs PHP
        phpExecutable: null,             // PHP binary path, of PHP 8.3 or newer (auto-detected)
        phpOptions: [],                  // Arguments of the PHP binary, such as ['-d', 'memory_limit=512M']
        env: [],                         // Environment variables of PHP, false removes one
    ),
    maxHostConnections: 6,               // Requests that can run at the same time
);
```

### Choosing the Server

| Server | What it needs | When to choose it |
|---|---|---|
| `BuiltInServer`, the default one | The PHP you already have, and the right to start a process and to listen on `127.0.0.1` | Tests, CI, and most of the other cases |
| [`PhpCgiServer`](#keeping-the-processes) | `php-cgi`, the right to start a process, not Windows | Many requests from the same process, `.user.ini` files, large uploads |
| [`PhpFpmServer`](#using-a-running-php-fpm) | A PHP-FPM that already runs | The script must run as on your site, or your host disables `proc_open()` |
| [`ChainServer`](#order-of-preference) | One of the others | The same code runs on several machines |

`PhpCgiServer` runs each script with `php-cgi`, over FastCGI, as Apache and nginx do with PHP-FPM:

```php
use n5s\HttpCli\Client;
use n5s\HttpCli\Server\PhpCgiServer;

$client = new Client('/path/to/your/app', server: new PhpCgiServer());
```

It has the three parameters of `BuiltInServer`, and `maxRequests`, which [keeps the processes](#keeping-the-processes). The library never takes it by itself.

With these two servers, the PHP of `phpExecutable` must be 8.3 or newer, as the one that runs the library. `isAvailable()` doesn't check its version.

What `PhpCgiServer` brings:

- The script gets and sends almost the same thing as behind a web server: `Status:` headers work, and there is no router in the stack traces.
- PHP reads the `.user.ini` files.
- PHP doesn't keep the body of the request in memory. For an upload of 100 MB, it takes about 100 MB less.
- There is no port. The client and PHP talk through a Unix socket, in a directory that only your user can open.
- PHP waits for a client that is busy, it never gives up a large response.

It is not faster by default: each request starts a new process with both servers, and `php-cgi` takes some milliseconds more. It is much faster when you [keep the processes](#keeping-the-processes).

`php-cgi` must be installed. Without a `phpExecutable`, the client looks for it next to the PHP that runs, then in the directory where PHP was installed, but not in the `PATH`, which can have another version. On Debian and Ubuntu, it is in a package such as `php8.3-cgi`. The official Docker images of PHP have it in the `cli` variant only, and Homebrew always installs it. When it is missing, and on Windows, where it doesn't work, the first request throws a `ConnectException`.

What differs from the built-in server, and from the [differences](#behavioral-differences) below:

- **SAPI**: `PHP_SAPI` is `cgi-fcgi`.
- **Settings**: PHP reads `php-cgi-fcgi.ini` if there is one, or `php.ini`. On Debian and Ubuntu, it is the one of `/etc/php/8.3/cgi`, which can have other settings than the one of the command line. `phpOptions` can't change `cgi.fix_pathinfo`, `doc_root` and `user_dir`, which choose the script that runs.
- **Environment**: `$_SERVER` also has the environment variables of PHP, and `getenv()` also has the values of the request. The variables of your process that describe a request, such as `HTTPS`, `HTTP_*` or `REMOTE_USER`, are not given to PHP. `env` can add them, except `QUERY_STRING`, `REQUEST_METHOD`, `GATEWAY_INTERFACE`, `SERVER_NAME` and `SERVER_SOFTWARE`: the constructor throws an `InvalidArgumentException`.
- **Server parameters**: `serverParams` can't have another `SCRIPT_FILENAME`, nor `REDIRECT_URL`, `PHP_VALUE` and `PHP_ADMIN_VALUE`, which change what PHP does. PHP makes `PHP_SELF`, `REQUEST_TIME` and `REQUEST_TIME_FLOAT` itself, `serverParams` can't change them. It also reads the request there: `QUERY_STRING` changes `$_GET` too, and `HTTP_X_NAME` changes `getallheaders()`.
- **Request headers**: `getallheaders()` builds the names again (`Content-Md5`). A header whose name has something else than letters, digits and `-`, and the `Proxy` one, don't reach the script. Each header must be smaller than 64 KB, the URL and each of the `serverParams` too.
- **Reason phrase**: `header('HTTP/1.1 200 Fine')` doesn't change the one of a `200`, `header('Status: 200 Fine')` does.
- **Large bodies**: With PHP 8.6 too, the script runs when the body is above `post_max_size`, with an empty `$_POST`.
- **Sessions**: With `Client::request()`, the library sets `auto_prepend_file` to give its session to the script. It replaces the one of your `php.ini`, and its file is the first one of `get_included_files()`. If a `.user.ini` or your `phpOptions` set it to something else, the request throws a `TransportException`. The [adapters](#framework-adapters) don't use it.
- **Error output**: What `error_log()` writes comes with the response. When a timeout or a crash stops the script before its output has left, it is lost, but not what the script writes to `php://stderr`: the `getErrorOutput()` of the exception has it.
- **Temporary directory**: The path of a socket is short, about 100 bytes. When the real path of the temporary directory has more than about 60 bytes, the request throws a `ConnectException`.
- **Streaming**: PHP keeps up to 8 KB of output until `flush()` or the end of the script, even with `output_buffering=0`. With PHP 8.3, a `flush()` before any output doesn't send the headers.

### Keeping the Processes

Most of the time of a small request is the start of PHP. `PhpCgiServer` can keep its processes for the next requests, as PHP-FPM does:

```php
$client = new Client('/path/to/your/app', server: new PhpCgiServer(maxRequests: 500));
```

`maxRequests` is the number of requests that a process answers before a new one replaces it: `1` by default, `0` for no limit. Use it when you send many requests from the same PHP process, in a test suite or a crawler for example: a small script then answers in less than a millisecond, instead of about 15 on Linux and 190 on macOS. The first request is not faster.

A script starts as in a new process: PHP removes the variables, the classes, the session, the uploads and the changes of `ini_set()` after each request. It also sees your files as they are now: the change of a script, of the target of a link or of a `.user.ini` file is there at the next request.

What a process keeps, as with PHP-FPM:

- The scripts that OPcache has compiled, the APCu cache, the persistent connections to a database, and what other extensions hold in memory. When one of your tests must not see what another one has left there, keep `maxRequests: 1` for it.
- Its environment and its `php.ini`: the processes that are already started don't see that you change them. Create another server.
- What a script changes in the process itself with the `posix_*`, `pcntl_*` and `proc_nice()` functions: its priority, its limits, the signals it blocks.

What to know:

- **Memory**: The processes stay as long as the server does, so usually as long as the client, even when they have nothing to do. A client that has sent six requests at once keeps six processes, of about 30 MB each for a small script, and 50 to 75 MB with a framework. They end with your process, or when you `unset()` the client.
- **Number of processes**: `maxHostConnections` is also the largest number of processes. Only the callbacks that send requests can have more of them, and these ones stop as soon as a request ends. When two clients share a server, a request stops the processes above the limit of its own client.
- **Your open files**: A process of PHP also gets the files and the sockets that are open in yours when it starts, and keeps them open. A file that you lock with `flock()` stays locked after `fclose()`, unless you call `flock($file, LOCK_UN)` before. A port that you listen on stays in use until the process ends.
- **Who gets which process**: A process always has the same document root, and runs either the requests that have a session, the ones of `Client::request()`, or the ones that have none, as with the [adapters](#framework-adapters). When you mix them, there are more processes to start.
- **Requests that fail**: A timeout, a `cancel()` or a crash stops the process of this request, not the other ones. When a process has ended while it was waiting, a new one gets the request. A script never runs twice.
- **Settings**: The library sets `opcache.enable=1`, `opcache.validate_timestamps=1`, `opcache.revalidate_freq=0`, `opcache.file_update_protection=2`, `opcache.revalidate_path=1`, `realpath_cache_size=0` and `user_ini.cache_ttl=-1`, and disables `opcache.preload`, `opcache.file_cache` and `opcache.jit`. `phpOptions` can change them again. If no symbolic link changes while the server lives, `'-d', 'opcache.revalidate_path=0', '-d', 'realpath_cache_size=4M'` makes the requests faster with a framework: 4 ms instead of 17 for a small page of Symfony on a Mac. If a link changes, PHP can still run the files of the old target. OPcache looks at the time of a file: if you replace a file with another one that has exactly the same time, add `'-d', 'opcache.enable=0'`.
- **Programs that a script leaves behind**: What they write to the error output can be in the one of another request.
- **`pcntl_fork()` in a script**: The copy must end with `posix_kill(getmypid(), SIGKILL)`. With `exit`, it waits for other requests, as `php-cgi` does, and nobody stops it.

### Using a Running PHP-FPM

`PhpFpmServer` sends the requests to a pool of PHP-FPM that already runs, the one of your site for example. The library never starts, stops or configures it:

```php
use n5s\HttpCli\Client;
use n5s\HttpCli\Server\PhpFpmServer;

$client = new Client('/var/www/public', server: new PhpFpmServer('/run/php/php8.4-fpm.sock'));
$client = new Client('/var/www/public', server: new PhpFpmServer('127.0.0.1:9000'));
```

Choose it when the script must run exactly as on your site, with the same user, the same `php.ini` and the same OPcache, for example to warm up a cache from a cron job. It is also the fastest one from the first request, because there is no PHP to start. For tests, take one of the two others: they need nothing that runs, and leave nothing in the PHP of your site.

The address is the value of the `listen` directive of the pool, in a file such as `/etc/php/8.4/fpm/pool.d/www.conf`. It is also what `fastcgi_pass` has in the configuration of nginx, `unix:/run/php/php8.4-fpm.sock` for example. It can be the absolute path of a socket, with or without `unix:`, a host and a port (`127.0.0.1:9000`, `[::1]:9000`), or a port alone, which is one of `127.0.0.1`. Anything else throws an `InvalidArgumentException`.

When nothing listens there, or when your user has no right to open the socket, the request throws a `ConnectException` at once, with the address and the reason. Look at `listen.owner`, `listen.group` and `listen.mode` in the second case.

What differs from the other servers:

- **User**: The script runs as the user of the pool, `www-data` for example, not as yours. The files it creates belong to this user. Your own user must be able to read the script too: the library looks at it first, and answers with a `403` when it can't.
- **Files**: The pool must see your document root under the same path. It doesn't in a container or with a `chroot` that has another one. When it can't open the script, or refuses its extension, the response is its own `404` or `403`.
- **Configuration**: It is the one of the pool. There is no `phpExecutable`, `phpOptions` nor `env`, and the script doesn't get the environment of your process. `PATH_TRANSLATED` is never sent.
- **Fatal errors**: When the `php.ini` of the pool has `display_errors` on, the status is a `200` and the message is in the content.
- **Changes of your files**: The pool decides when it sees them. With the default settings, it can take 2 seconds for a script that OPcache has compiled, and 5 minutes for a `.user.ini`. When a script is a link that gets another target, or when your document root goes through a link that you move to another release, the script of the URL stays the old one until PHP-FPM is reloaded, unless the pool has `opcache.revalidate_path=1`. Without OPcache, it takes 2 minutes. With `opcache.validate_timestamps=0`, no change is seen before a reload.
- **Sessions**: The pool keeps them, with your real ones. Send the cookie of the session with the next request, as a browser does. A request with `session()` throws an `InvalidArgumentException`, even with an empty array, and `getSession()` returns `null`.
- **Error output**: `getErrorOutput()` only has what the pool sends with the response: the errors of PHP and `error_log()`, unless the `error_log` setting sends them to a file. It is empty when `fastcgi.logging` is off, as in the official Docker images. What the script writes to `php://stderr` is not there.
- **SAPI**: `PHP_SAPI` is `fpm-fcgi`. `fastcgi_finish_request()` works: you get the response, and the script goes on.
- **Requests and responses**: What is said of [`PhpCgiServer`](#choosing-the-server) about the server parameters, the request headers, the reason phrase, the large bodies and the streaming is also true here.
- **Timeouts**: A timeout or a `cancel()` closes the connection, but nobody can stop the script: it goes on in the pool until it writes something or ends. When all the workers of the pool are busy, the request waits for one, and this wait counts in the timeouts. A request that is given up while it waits can still run later.
- **Pool that is full**: When too many requests wait already (`listen.backlog`), the request throws a `ConnectException` and is not sent: at once with a socket, after its timeout or 5 seconds with a port on Linux. With a port on macOS, the response can also be a `500`. The library never sends a request twice.
- **Reload**: When PHP-FPM is reloaded or a worker crashes, its requests get a `500`, or a `TransportException` when a part of the response has arrived. The script may have run to its end, in part, or not at all.

**Don't call the pool that runs your own code**, unless it has workers to spare. A site that sends a request to its own pool keeps one worker while it waits for another one. When all the workers do this, none is left to answer, and all of them wait until their timeout. Use another pool for these requests, or another server. If you can't, give them a short `timeout`, and keep `pm.max_children` well above the number of visitors who can trigger one at the same time.

`maxHostConnections` is still the number of requests that the client sends at once. Keep it below `pm.max_children`, so that your visitors find a worker too.

The pool can be on another machine if it has the same files under the same path. The requests are not encrypted, and PHP-FPM runs what anybody who can connect asks: only do it on a network you trust.

PHP-FPM doesn't exist on Windows. The address of another FastCGI server may work there, but it is not tested.

### Order of Preference

When the same code runs on several machines, `ChainServer` takes the first server that is available, as a browser takes the first image format it knows:

```php
use n5s\HttpCli\Client;
use n5s\HttpCli\Server\BuiltInServer;
use n5s\HttpCli\Server\ChainServer;
use n5s\HttpCli\Server\PhpCgiServer;
use n5s\HttpCli\Server\PhpFpmServer;

$client = new Client('/var/www/public', server: new ChainServer([
    new PhpFpmServer('/run/php/php8.4-fpm.sock'),
    new PhpCgiServer(maxRequests: 500),
    new BuiltInServer(),
]));
```

Put `BuiltInServer` last: it is available nearly everywhere, so the servers after it are never used. On a host that disables `proc_open()`, only `PhpFpmServer` works.

It chooses at the first request, then all the requests go to the same server, for all the clients that share it. When this server stops, the requests throw a `ConnectException`: no other server gets them, because a script could run twice. When no server is available, the exception has the reason of each one, and the next request looks again.

`isAvailable()` tells the same for any server, for example to know whether `php-cgi` is installed:

```php
(new PhpCgiServer())->isAvailable(); // true or false
```

It runs no script. PHP-FPM counts it as a connection, and a pool with `pm = ondemand` can start a worker for it.

| Server | It is available when |
|---|---|
| `PhpFpmServer` | PHP-FPM listens at this address, even when all its workers are busy: the request then waits for one, as it does without `ChainServer`. A program that says nothing for a second is taken for a busy PHP-FPM, any other one is not |
| `PhpCgiServer` | `proc_open()` and the other functions it needs are enabled, `php-cgi` and `/bin/sh` are found, the temporary directory can be written and its path is not too long for a socket. Never on Windows |
| `BuiltInServer` | `proc_open()` and the other functions it needs are enabled, `php` is found, and the temporary directory can be written |

So it can't tell that a request will work. A pool can answer without seeing your document root, in another container for example: the response is then a `404`. And what the `open_basedir` setting hides is not found, even if PHP could run it.

The servers don't give exactly the same responses, because their `php.ini`, their user and their sessions can be different: read what is said of each one above. With the list of the example, a cron job of `root` runs the script as the user of the pool. When PHP-FPM is stopped, or when too many requests wait for it already, it runs the script as `root`, and all the next ones too. If the user of the script matters, use `PhpFpmServer` alone. Don't use `ChainServer` in a test suite, which would depend on the machine. And leave `PhpFpmServer` out of the list if you use `session()`.

### Requests at the Same Time

With Guzzle, Symfony HttpClient and WordPress Requests, a client runs 6 PHP processes at once by default. The other requests wait for their turn, in the order they were started. The wait doesn't count in the timeouts, so you can start as many requests as you want.

Raise `maxHostConnections` when your scripts spend their time waiting (for a database or another site), or when your machine has more than 6 processors. Raise it too when your scripts wait for each other: with a limit of 6, 7 scripts that need each other reach their timeout. Lower it on a small machine, or when your host limits the number of processes: two small `sh` processes watch each PHP, except on Windows. The limit is the one of a `Client`: two clients run up to 12 processes, unless you give them the same `server`.

No option limits the wait itself. A synchronous request waits for all the ones you have started before it, and scripts that never end block the next requests: give a `timeout` to Guzzle, which has none by default. With Symfony HttpClient, a response that waits follows the `timeout` of the ones that run when it is longer than its own.

### PHP Settings

For `php-cgi`, see also [Choosing the Server](#choosing-the-server). With `PhpFpmServer`, the settings are the ones of the pool, and this section doesn't apply. The built-in server reads `php-cli-server.ini` if there is one, or `php.ini`, never `php-cli.ini`. The library sets `opcache.enable=0` (except when you [keep the processes](#keeping-the-processes)), `display_errors=0` and `log_errors=1`, and keeps the sessions and the uploads in a private directory, that it removes. `phpOptions` can change these settings again.

Leave `display_errors` off, as in production: PHP answers a fatal error with a `500` only when it doesn't display it. The message is in `getErrorOutput()`, unless your `error_log` setting sends it elsewhere.

### Environment and `$_SERVER`

Except with `PhpFpmServer`, PHP inherits the environment of your process, and `env` adds to it: the script reads it with `getenv()`. A variable that your process sets with `putenv()` must be in its `$_ENV` too. `$_ENV` has it too when `variables_order` contains `E`, which is not the case in the `php.ini` files that come with PHP. `$_SERVER` only has the entries of the request, and the ones you give:

```php
$client = new Client(
    documentRoot: '/path/to/your/app',
    serverParams: ['APP_ENV' => 'test'],
    server: new BuiltInServer(
        phpOptions: ['-d', 'variables_order=EGPCS'],
        env: ['APP_ENV' => 'test'],
    ),
);
```

`serverParams` wins over the request. Give the variables that your application needs, not the whole `getenv()`: a variable such as `HTTPS` or `SERVER_NAME` would replace the value of the URL, and with PHP-FPM `getenv()` also has the headers of the request that your process answers.

WordPress looks at `SERVER_SOFTWARE` to know if the server can rewrite URLs. Without a name that it knows, its permalink settings suggest URLs with `/index.php/`. `serverParams: ['SERVER_SOFTWARE' => 'nginx']` gives the usual ones. With `Apache`, WordPress also writes the `.htaccess` of your project when you save these settings.

### Sharing a Server

Several clients can use the same server, for example to give each document root its own `Client`. PHP then keeps the sessions of all of them in the same place, as a pool of PHP-FPM always does. A clone of a `Client` uses the same server too, a clone of a server is another one with the same parameters. None of them can be serialized.

### Static Files

By default, only PHP scripts are handled: a request for `/assets/app.css` runs the front controller, like any path that isn't the one of a PHP script. Pass a `StaticFiles` to serve the files of the document root as a web server does, before the request reaches the front controller:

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

The client answers these requests itself, PHP is not started. Only `GET` and `HEAD` requests are concerned. Everything that isn't served (a file that doesn't exist, another method, a file refused by the rules below) goes to the front controller, exactly as it does without `StaticFiles`.

Not every file of the document root is served:

- Only the extensions listed in `StaticFiles::DEFAULT_CONTENT_TYPES` are served (HTML, CSS, JavaScript, JSON, images, fonts, audio and video). It is an allow list, so a `.php.bak`, `.sql` or `.yaml` file is never sent. Pass your own `contentTypes` to change it, `php` can't be one of them.
- Hidden files and directories (a name starting with a dot) are never served, except `.well-known`.
- Names are compared byte for byte, as on a case-sensitive filesystem. `/assets/APP.CSS` is not served for `assets/app.css`, on macOS and Windows either.
- The path of a directory, such as `/docs/`, gives its `index.html` when it has no `index.php`. `/docs` goes to the front controller, there is no redirect. So does `/`, unless `frontController` is `null`.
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
| `version` | ✅ `1.0`, `1.1`, `2.0` and `3.0`, the request and the response are in `HTTP/1.1` whatever it is. The cURL handler of Guzzle 7 can refuse `3.0` |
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

Running PHP for each request, with its built-in server, comes with some limitations. Some of them don't exist with [`PhpCgiServer`](#choosing-the-server) and [`PhpFpmServer`](#using-a-running-php-fpm):

### Not Supported

| Feature | Reason |
|---------|--------|
| Keep-alive | Each request has its own connection to PHP |
| HTTP/2, HTTP/3, WebSockets | The built-in server of PHP doesn't have them |
| Real SSL/TLS | No actual HTTPS handshake (URLs are parsed, not connected) |
| Output streaming, Server-Sent Events | You get the response once the script is over. The callbacks of [`send()`](#sending-a-request-as-it-is) get it while the script runs, and so do `sink`, `on_headers` and `progress` with Guzzle |
| `fastcgi_finish_request()` | FPM-specific function, it works with [`PhpFpmServer`](#using-a-running-php-fpm) only |
| APCu user cache, OPcache | Each request starts a new PHP process, unless you [keep them](#keeping-the-processes) or [use PHP-FPM](#using-a-running-php-fpm) |

### Behavioral Differences

- **Script resolution**: The path of the URL decides which script runs:
    - `/page.php` runs this file of the document root, and `/page.php/a/b` too, with `/a/b` in `$_SERVER['PATH_INFO']`.
    - `/admin/` runs `admin/index.php` if there is one, even when your front controller has a route for `/admin/`.
    - Any other path runs the front controller, `/` and `/admin` included, unless it is a static file and [static files](#static-files) are enabled. With `frontController: null`, `/` runs `index.php`, and the other ones give a `404`.

    The path is decoded first: `/%61dmin/` is `/admin/`. The script must be a file inside the document root, symbolic links included. If it is not, or if it doesn't exist, the client returns a `404` without starting PHP. A script that can't be read gives a `403`.
- **Host**: The host of the URL only fills `$_SERVER`, every request is answered from your document root. When the HTTP client follows a redirect to another site, that site is never contacted, your document root answers instead. Guzzle and WordPress Requests follow redirects, and so do Symfony's `HttpBrowser` and decorators such as `NoPrivateNetworkHttpClient`.
- **WordPress Requests without `blocking`**: With `'blocking' => false`, as WordPress does for `wp-cron.php`, Requests doesn't want the response. The script still runs to its end before the call returns, because PHP stops with the request. The `timeout` option is ignored, the limit is 60 seconds. If the script fails or takes longer, the caller is not told. An exception is only thrown when PHP can't start or refuses the request.
- **Many requests at once**: A client runs `maxHostConnections` PHP processes at the same time, 6 by default, and the other requests [wait for their turn](#requests-at-the-same-time). This wait doesn't count in `timeout`, nor in the `max_duration` of Symfony HttpClient. The clients that use cURL count it. The request that follows a redirect or a retry waits for its turn again. A request whose callback runs (`on_headers` of Guzzle for example) doesn't count in the limit, so the callback can send other requests.
- **Redirects with Symfony HttpClient**: They are followed on the same host only. `http` and `https` with their default ports are the same host, another port or a subdomain such as `www.` is not. The other redirects are not followed: the response is the `3xx` one, and `getInfo('redirect_url')` gives the target.
- **Responses of Symfony HttpClient**: `stream()` gives nothing before the end of the script, and the whole body is kept in memory, even with `'buffer' => false`. If the script fails after its headers, you get the exception but not the status. A response that is destroyed without being read waits for the end of the script, not only for its headers. The ones you still have when your process ends are waited for too. Call `cancel()` to stop PHP.
- **Large responses of Symfony HttpClient**: PHP gives up a large response that nobody reads for ten seconds, and the response throws a `TransportExceptionInterface`. Reading any response of the client is enough to receive the others.
- **Fatal errors**: A script that ends with a fatal error returns a `500`, as in production, unless it had already set another status or sent its headers. With `display_errors` on, the status stays `200`, as with any web server.
- **PHP that crashes**: When PHP dies before it has sent anything (a segmentation fault, a `kill -9`), the response is an empty `500`, and the last line of `getErrorOutput()` tells it, with the exit code of PHP when there is one. When a part of the response has arrived, the request throws a `TransportException`.
- **End of your process**: Except with `PhpFpmServer`, PHP ends with it, even when a `kill -9` ends it. Only temporary files are left then. A script that is given up, after a timeout or a `cancel()`, is killed at once too: its shutdown functions don't run. A copy of your process made with `pcntl_fork()` can keep PHP alive until the copy ends. On Windows, or without a `/bin/sh`, a process that is killed can leave PHP running.
- **SAPI**: `PHP_SAPI` is `cli-server`. Some front controllers return `false` in this case to let the server send a static file: the response is then a `404` that tells to enable [static files](#static-files).
- **Response headers**: They are the ones of PHP, `X-Powered-By` included when `expose_php` is on, and with the default type spelled `Content-type`. A repeated header is not joined into one, a `204` and a `304` keep their `Content-type`, and a `Status:` header doesn't change the status. When a script sends `Transfer-Encoding: chunked` and writes the chunks itself, you get them as they are.
- **Request headers**: `getallheaders()` keeps the case you give to the names, and a name with a `_` or a `.` reaches the script. `SERVER_NAME` and `SERVER_PORT` come from the URL, even with another `Host` header.
- **`filter_input()`**: `INPUT_SERVER` only has `QUERY_STRING` and the headers of the request, as with any built-in server of PHP: `filter_input(INPUT_SERVER, 'REQUEST_URI')` is `null`. Use `$_SERVER`.
- **Included files**: The library has a file that PHP runs before your script. It is the first one of `get_included_files()`, and the last frame of a stack trace. An `auto_prepend_file` runs before it, when `REQUEST_URI` still starts with a random directory.
- **Limits**: The URL and the headers can't be larger than 80 KB together. The path of the URL, without the query string, can't be larger than 16 KB with PHP 8.3, nor before PHP 8.4.29, 8.5.14 and 8.6.1. A larger request throws an exception. With PHP 8.6, a body above `post_max_size` gives a `413`. `max_execution_time` applies, unlike on the command line.
- **Large responses**: PHP gives up a large response that nobody reads for ten seconds. It only concerns the [adapters](#framework-adapters), when your process is busy with something else.
- **Open files**: PHP gets the files and the sockets that are open in your process. With more than a thousand of them, its built-in server starts but never answers: the request ends with its timeout, or never without one. `PhpCgiServer` and `PhpFpmServer` have no such limit.
- **Network**: PHP must be able to listen on `127.0.0.1`, which some containers and sandboxes forbid.
- **Static files**: Images, fonts, CSS and JS are not served unless you enable [static files](#static-files). The whole file is read in memory, except for a `HEAD` request. Conditional requests (`If-Modified-Since`) and `Range` requests are not handled: the response is always a `200` with the whole file.
- **Performance**: Starting PHP for each request takes time, unless you [keep the processes](#keeping-the-processes) or [use PHP-FPM](#using-a-running-php-fpm), but there is no DNS resolution, TLS handshake or network latency.

## License

MIT
