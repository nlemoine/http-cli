<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use LogicException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;

/**
 * Runs each script with its own `php-cgi`, over FastCGI, on a Unix socket that only the current user can open.
 *
 * Its constructor is public API, its methods are internal: a user chooses a server for a client, he doesn't write one.
 *
 * No process is left when the current one ends, even when a signal kills it. The private directory then stays.
 *
 * @extends AbstractServer<FastCgiConnection>
 */
final class PhpCgiServer extends AbstractServer
{
    private const string SOCKET_FILE = 's';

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
     * @param string|null $phpExecutable Path of php-cgi 8.3 at least. Null finds the one that was installed with the PHP of
     *                                   the current process, at the first request. A relative path with a separator starts
     *                                   from the document root of the request.
     * @param list<string> $phpOptions Arguments for php-cgi, such as ['-d', 'memory_limit=256M']. They win over the ones set
     *                                 here, except the ones that choose the script to run.
     * @param array<string, string|false> $env Environment variables of PHP, on top of the ones of the current process.
     *                                         False removes one. The script finds them in $_SERVER too.
     * @throws InvalidArgumentException
     * @throws LogicException On Windows
     */
    public function __construct(
        ?string $phpExecutable = null,
        array $phpOptions = [],
        array $env = [],
    ) {
        if (DIRECTORY_SEPARATOR === '\\') {
            // It has to listen on a port there, where any user of the machine can make it run any file
            throw new LogicException('PhpCgiServer does not work on Windows. Use BuiltInServer, the default one.');
        }

        foreach (self::REFUSED_VARIABLES as $name) {
            if (($env[$name] ?? false) !== false) {
                throw new InvalidArgumentException(sprintf('php-cgi can not have the environment variable %s: it describes a request. The server parameters of the client can.', $name));
            }
        }

        parent::__construct($phpExecutable, $phpOptions, $env);
    }

    /**
     * @internal
     */
    public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        $connection = new FastCgiConnection($request, ServerParams::toCgi($request, $script, $documentRoot, $serverParams), $options);
        $directory = $this->getProcessDirectory();
        $process = new ServerProcess([
            $this->getPhpExecutable(),
            ...$this->getPhpOptions($directory, $options->session === null ? [] : [
                'auto_prepend_file' => dirname(__DIR__) . '/Runtime/prepend.php',
                'n5s_http_cli.session' => $directory->getPath(self::SESSION_FILE),
            ]),
            // With other values, PHP can run another file than the one of SCRIPT_FILENAME
            ...self::getSettingOptions([
                'cgi.fix_pathinfo' => '1',
                'doc_root' => '',
                'user_dir' => '',
            ]),
            '-b', self::getSocketPath($directory),
        ], $documentRoot, $this->getEnv(), $directory, isWatched: true);

        return $this->add($connection, $process, [], $options, $maxHostConnections);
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
        return substr($connection->getStderr() . $process->getErrorOutput(), -ServerProcess::MAX_ERROR_OUTPUT_SIZE);
    }

    /**
     * @throws ConnectException
     */
    private static function getSocketPath(TemporaryDirectory $directory): string
    {
        $path = $directory->getPath(self::SOCKET_FILE);
        // Of the system, without the NUL byte
        $maxLength = PHP_OS_FAMILY === 'Linux' ? 107 : 103;

        if (strlen($path) > $maxLength) {
            throw new ConnectException(sprintf(
                'The path of the socket of php-cgi is too long, %d bytes instead of %d: "%s". Choose a shorter temporary directory, with the TMPDIR variable for example.',
                strlen($path),
                $maxLength,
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
            'PHP_FCGI_MAX_REQUESTS' => '1',
            // Processes that would share the socket
            'PHP_FCGI_CHILDREN' => false,
            'PHP_FCGI_BACKLOG' => false,
            'FCGI_WEB_SERVER_ADDRS' => false,
        ] + $this->env + array_fill_keys($names, false);
    }

    /**
     * Never the one of the PATH, which can be another version of PHP.
     *
     * @throws ConnectException
     */
    private function getPhpExecutable(): string
    {
        if ($this->phpExecutable !== null) {
            return $this->phpExecutable;
        }

        // The current process can be a php-fpm, or a web server that has no binary of PHP. Silenced: open_basedir can forbid
        // to look there.
        $php = @is_file(PHP_BINARY) ? PHP_BINARY : null;
        $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $names = preg_match('/^php(?:-cgi|-fpm)?([\d.]*)$/D', basename((string) $php), $matches) === 1 ? ['php-cgi' . $matches[1]] : ['php-cgi' . $version, 'php-cgi'];

        foreach ($php === null ? [PHP_BINDIR] : [dirname($php), PHP_BINDIR] as $directory) {
            foreach ($names as $name) {
                if (@is_executable($directory . '/' . $name)) {
                    return $this->phpExecutable = $directory . '/' . $name;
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
}
