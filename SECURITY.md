# Security policy

`n5s/http-cli` runs PHP scripts as if they were served by a web server. This page explains how to report a security problem, and what does and doesn't count as a vulnerability.

## This is a side project

I maintain this library in my spare time. I'll always try to deal with reports as quickly as I can, but it can sometimes take me a while to reply. If you haven't heard back after a couple of weeks, feel free to add a comment to your report.

## Which versions get fixes

Only the latest `2.x` release gets security fixes. To leave `1.x`, see [UPGRADE-2.0.md](UPGRADE-2.0.md). Please upgrade to the latest release and check that the problem still happens there before you report it.

| Version      | Gets security fixes |
| ------------ | ------------------- |
| 2.x (latest) | Yes                 |
| Older        | No                  |

## How to report a problem

Please report it privately through GitHub:

**[Report a vulnerability](https://github.com/nlemoine/http-cli/security/advisories/new)**

Please don't open a public issue, pull request or discussion about a security problem.

These things help me fix a problem quickly:

- **Something I can run.** A minimal document root and the few lines of PHP that call the client. Run it against the latest release or the `main` branch.
- **What went wrong.** What you expected to happen, what actually happened, and why it's unsafe.
- **How the client is used.** Whether you call `Client` directly or go through the Guzzle, Symfony HttpClient or WordPress Requests adapter, and where the request URL and options come from.
- **Your PHP version and operating system**, if the problem seems to depend on them.

You're welcome to use AI tools to find problems. Before you send a report, please run the example yourself and include what it printed. I'll close reports I can't reproduce.

## What happens after you report

1. I check that I can reproduce the problem.
2. If I can, I accept your report as a draft advisory and work on a fix in private.
3. I release the fix and publish the advisory, with a CVE where one applies.
4. I credit you in the advisory, unless you'd rather I didn't.

Before you report, please look through the [published advisories](https://github.com/nlemoine/http-cli/security/advisories) and the [CHANGELOG](CHANGELOG.md) in case it's already been fixed. Please keep the details to yourself until the advisory is published.

## What counts as a vulnerability

The client starts PHP, with its built-in server or with `php-cgi`, to run a script from the document root you configure, as the same user and with the same permissions as the code that calls it. With `PhpFpmServer`, it starts nothing: it sends the request to a PHP-FPM pool that already runs, and the script has the user and the permissions of this pool. With `ChainServer`, both depend on the server that is available at the first request. In all cases, it replaces a web server, not a sandbox.

Please report these:

- **Running something other than the intended script.** A request URL or option that makes the client run a file outside the configured document root, run code chosen by whoever controls the request, or change how the PHP binary is started.
- **The executed script reaching into the calling process.** A way for the script's output to do more than produce a response, for example through the data the client reads back from the child process.
- **Changing a PHP-FPM pool.** With `PhpFpmServer`, a request that changes the settings of the pool, or anything that the next requests of the real site would see, without the script doing it itself.
- **Leaks between requests.** Session data, superglobals or uploaded files from one request showing up in another.
- **Unsafe temporary files.** Uploaded file contents left behind on disk, or readable by other users.
- **Serving a file that shouldn't be served.** With `StaticFiles` enabled, a request URL that returns a file outside the document root and the allowed roots, a hidden file, or a file whose extension isn't in the content type list (the source of a PHP script, for example).

These aren't vulnerabilities:

- **Anything the executed script does on its own.** It runs with your permissions on purpose, or with the ones of the PHP-FPM pool you choose.
- **Environment variables of the calling process.** A PHP process that the client starts inherits them, like any process you start, so `getenv()` can read them, and `$_ENV` when `variables_order` contains `E`.
- **What PHP itself keeps in a process that you choose to keep**, with `maxRequests` of `PhpCgiServer`: OPcache, APCu, persistent connections and the memory of the extensions are shared by the requests of this server, as with PHP-FPM.
- **Enums in the session of a script.** To give you this session, PHP loads the class of each enum it holds in your process, with your autoloaders. The script chooses these names, so your autoloaders can be asked for any class, even one that isn't an enum. PHP creates no object of it, and the objects of the session never get one of your classes.
- **Who can reach your PHP-FPM pool, and what it is allowed to do.** The address you give to `PhpFpmServer`, the rights of the socket and the configuration of the pool are yours. The connection is not encrypted.
- **Variables you choose to pass to the script**, with `serverParams`, `env` or `phpOptions`.
- **Files you choose to serve** with `StaticFiles`: the extensions you add to the content types, and the files of the directories you list in `allowedRoots`.
- **Problems in Guzzle, Symfony HttpClient or WordPress Requests themselves.** Please report those to the project concerned.
- **Problems that only affect versions that don't get fixes.**
- **Differences from a real web server with no security impact.** Please open an ordinary issue instead.

If you're not sure whether something counts, report it privately anyway and I'll let you know.
