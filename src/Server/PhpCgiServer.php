<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\Connection\FastCgiConnection;
use n5s\HttpCli\Server\Process\ServerProcess;
use n5s\HttpCli\Server\Process\TemporaryDirectory;

/**
 * Runs the scripts with `php-cgi`, over FastCGI, on a Unix socket that only the current user can open.
 *
 * Its constructor and isAvailable() are public API, its other methods are internal: a user chooses a server for a client,
 * he doesn't write one.
 *
 * No process is left when the current one ends, even when a signal kills it. The private directory then stays. A copy that
 * a script has made with pcntl_fork() can stay too.
 *
 * @extends AbstractProcessServer<FastCgiConnection>
 */
final class PhpCgiServer extends AbstractProcessServer
{
    /**
     * Written before the script by the file that gives it its session
     */
    private const string PREPENDED_FILE = 'prepended';

    /**
     * php-cgi adds its environment to $_SERVER. These variables would describe a request, maybe the one that the current
     * process answers, and QUERY_STRING can make php-cgi ignore its options.
     */
    private const string CGI_VARIABLES = '/^(?:(?:HTTP|ORIG|PHP_AUTH|REDIRECT)_.*|AUTH_TYPE|CONTENT_(?:LENGTH|TYPE)|DOCUMENT_(?:ROOT|URI)|GATEWAY_INTERFACE|HTTPS|PATH_(?:INFO|TRANSLATED)|PHP_SELF|QUERY_STRING|REMOTE_(?:ADDR|HOST|IDENT|PORT|USER)|REQUEST_(?:METHOD|SCHEME|URI)|SCRIPT_(?:FILENAME|NAME|URI|URL)|SERVER_(?:ADDR|ADMIN|NAME|PORT|PROTOCOL|SIGNATURE|SOFTWARE))$/Ds';

    /**
     * With one of the last four, php-cgi believes that a web server runs it, and ends with an error. The request gives all
     * of them to the script.
     */
    private const array REFUSED_VARIABLES = ['QUERY_STRING', 'GATEWAY_INTERFACE', 'REQUEST_METHOD', 'SERVER_NAME', 'SERVER_SOFTWARE'];

    /**
     * For a process that runs several scripts: PHP sees the files as they are at each request, whatever php.ini says.
     */
    private const array KEPT_PROCESS_SETTINGS = [
        'opcache.enable' => '1',
        'opcache.validate_timestamps' => '1',
        'opcache.revalidate_freq' => '0',
        // The time of a file is in seconds: one that was just changed is not cached, it can change again
        'opcache.file_update_protection' => '2',
        // Their files are not looked at again
        'opcache.preload' => '',
        // Other programs write there, with their own settings
        'opcache.file_cache' => '',
        'opcache.file_cache_only' => '0',
        // With an extension such as Xdebug or PCOV, PHP writes a warning about it each time it starts
        'opcache.jit' => 'disable',
        // PHP would not see that a link has another target, or that a file comes first in the include path. OPcache also
        // keeps the path of each file then.
        'opcache.revalidate_path' => '1',
        'realpath_cache_size' => '0',
        // With 0, PHP reads .user.ini again only a second later
        'user_ini.cache_ttl' => '-1',
    ];

    /**
     * php-cgi reads it as a C int
     */
    private const int MAX_REQUESTS = 2 ** 31 - 1;

    /**
     * @param string|null $phpExecutable Path of php-cgi 8.3 at least. Null finds the one that was installed with the PHP of
     *                                   the current process, at the first request. A relative path with a separator starts
     *                                   from the document root of the request.
     * @param list<string> $phpOptions Arguments for php-cgi, such as ['-d', 'memory_limit=256M']. They win over the ones set
     *                                 here, except the ones that choose the script to run.
     * @param array<string, string|false> $env Environment variables of PHP, on top of the ones of the current process.
     *                                         False removes one. The script finds them in $_SERVER too.
     * @param int $maxRequests Requests that a process of PHP answers before another one replaces it, 0 for no limit. With
     *                         more than one, the processes stay until the server is destroyed.
     * @throws InvalidArgumentException
     */
    public function __construct(
        ?string $phpExecutable = null,
        array $phpOptions = [],
        array $env = [],
        private readonly int $maxRequests = 1,
    ) {
        foreach (self::REFUSED_VARIABLES as $name) {
            if (($env[$name] ?? false) !== false) {
                throw new InvalidArgumentException(sprintf('php-cgi can not have the environment variable %s: it describes a request. The server parameters of the client can.', $name));
            }
        }

        if ($maxRequests < 0) {
            throw new InvalidArgumentException('The maximum number of requests must be positive, or 0 for no limit.');
        }

        parent::__construct($phpExecutable, $phpOptions, $env);
    }

    /**
     * @internal
     */
    public function checkAvailability(): void
    {
        parent::checkAvailability();
        // It throws when it is too long
        self::getSocketPath(self::chooseProcessDirectory(self::chooseDirectory()));

        if (! ServerProcess::hasShell()) {
            throw new ConnectException('PhpCgiServer needs /bin/sh, which is missing or hidden by the open_basedir setting.');
        }
    }

    /**
     * @internal
     */
    public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        $this->checkSystem();
        $connection = new FastCgiConnection($request, ServerParams::toCgi($request, $script, $documentRoot, $serverParams), $options, $this->maxRequests !== 1);
        $directory = $this->getProcessDirectory();
        $process = new ServerProcess([
            $this->getPhpExecutable(),
            ...$this->getPhpOptions($directory, ($options->session === null ? [] : [
                'auto_prepend_file' => dirname(__DIR__) . '/Runtime/prepend.php',
                'n5s_http_cli.session' => $directory->getPath(self::SESSION_FILE),
            ]) + ($this->maxRequests === 1 ? [] : self::KEPT_PROCESS_SETTINGS)),
            // With other values, PHP can run another file than the one of SCRIPT_FILENAME
            ...self::getSettingOptions([
                'cgi.fix_pathinfo' => '1',
                'doc_root' => '',
                'user_dir' => '',
            ]),
            '-b', self::getSocketPath($directory),
        ], $documentRoot, $this->getEnv(), $directory, isWatched: true);

        return $this->addWithProcess($connection, $process, [], $options, $maxHostConnections);
    }

    protected function connect(Connection $connection, ServerProcess $process): void
    {
        $connection->open('unix://' . self::getSocketPath($process->directory));
    }

    protected function isResponseSent(Connection $connection, ServerProcess $process): bool
    {
        return $connection->isResponseSent();
    }

    protected function finish(Connection $connection, ServerProcess $process): void
    {
        if (is_file($process->directory->getPath(self::SESSION_FILE)) && ! is_file($process->directory->getPath(self::PREPENDED_FILE))) {
            throw new TransportException(rtrim('PHP has not run the file of the auto_prepend_file setting, which gives its session to the script. A .user.ini file or a PHP option can replace this setting, or forbid the file. ' . trim($this->getErrorOutput($connection, $process))));
        }

        $connection->finish();
    }

    protected function getErrorOutput(Connection $connection, ServerProcess $process): string
    {
        return substr($connection->getStderr() . $process->getErrorOutput(), -FastCgiConnection::MAX_STDERR_SIZE);
    }

    protected function checkSystem(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            // It has to listen on a port there, where any user of the machine can make it run any file
            throw new ConnectException('PhpCgiServer does not work on Windows. Use BuiltInServer, the default one.');
        }

        parent::checkSystem();
        self::checkFunctions(...FastCgiConnection::FUNCTIONS);
    }

    /**
     * Never the one of the PATH, which can be another version of PHP.
     */
    protected function findPhpExecutable(): string
    {
        // The current process can be a php-fpm, or a web server that has no binary of PHP. Silenced: open_basedir can forbid
        // to look there.
        $php = @is_file(PHP_BINARY) ? PHP_BINARY : null;
        $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $names = preg_match('/^php(?:-cgi|-fpm)?([\d.]*)$/D', basename((string) $php), $matches) === 1 ? ['php-cgi' . $matches[1]] : ['php-cgi' . $version, 'php-cgi'];

        foreach ($php === null ? [PHP_BINDIR] : [dirname($php), PHP_BINDIR] as $directory) {
            foreach ($names as $name) {
                if (@is_executable($directory . '/' . $name)) {
                    return $directory . '/' . $name;
                }
            }
        }

        throw new ConnectException(sprintf(
            'php-cgi was not found %sin %s. Install it (Debian and Ubuntu: php%s-cgi; the Docker images of PHP have it in the "cli" variant only), or give its path to PhpCgiServer.',
            $php === null ? '' : 'next to ' . $php . ' nor ',
            PHP_BINDIR,
            $version
        ));
    }

    /**
     * @throws ConnectException
     */
    private static function getSocketPath(TemporaryDirectory $directory): string
    {
        $path = $directory->getPath(ServerProcess::SOCKET_FILE);

        if (strlen($path) > FastCgiConnection::MAX_SOCKET_PATH_LENGTH) {
            throw new ConnectException(sprintf(
                'The path of the socket of php-cgi is too long, %d bytes instead of %d: "%s". Choose a shorter temporary directory, with the TMPDIR variable for example.',
                strlen($path),
                FastCgiConnection::MAX_SOCKET_PATH_LENGTH,
                $path
            ));
        }

        return $path;
    }

    /**
     * @return array<string, string|false>
     */
    private function getEnv(): array
    {
        $names = preg_grep(self::CGI_VARIABLES, array_map(strval(...), array_keys($_ENV + getenv()))) ?: [];

        return [
            'PHP_FCGI_MAX_REQUESTS' => (string) min($this->maxRequests, self::MAX_REQUESTS),
            // Processes that would share the socket
            'PHP_FCGI_CHILDREN' => false,
            'PHP_FCGI_BACKLOG' => false,
            'FCGI_WEB_SERVER_ADDRS' => false,
        ] + $this->env + array_fill_keys($names, false);
    }
}
