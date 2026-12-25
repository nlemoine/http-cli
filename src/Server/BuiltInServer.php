<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Runs each script with its own `php -S`, which listens on a port of 127.0.0.1 and ends after one request.
 *
 * Its constructor is public API, its methods are internal: a user chooses a server for a client, he doesn't write one.
 *
 * No process is left when the current one ends, even when a signal kills it. The private directory then stays. Without a
 * shell, on Windows for example, PHP can stay too.
 *
 * @extends AbstractProcessServer<HttpConnection>
 */
final class BuiltInServer extends AbstractProcessServer
{
    private const string ADDRESS = '127\.0\.0\.1:\d+';

    /**
     * What the router needs to know. It removes the file before the script runs.
     */
    private const string CONTEXT_FILE = 'context';

    /**
     * Written by the router when PHP gives up the response
     */
    private const string ABORTED_FILE = 'aborted';

    /**
     * @param string|null $phpExecutable PHP 8.3 at least. Null finds the one of the current process, at the first request. A
     *                                   relative path with a separator starts from the document root of the request.
     * @param list<string> $phpOptions Arguments for the PHP binary, such as ['-d', 'memory_limit=256M']. They win over the
     *                                 ones set here. Not -q: the script would send no headers.
     * @param array<string, string|false> $env Environment variables of PHP, on top of the ones of the current process.
     *                                         False removes one.
     */
    public function __construct(
        ?string $phpExecutable = null,
        array $phpOptions = [],
        array $env = [],
    ) {
        parent::__construct($phpExecutable, $phpOptions, $env);
    }

    /**
     * @internal
     */
    public function start(Request $request, Script $script, string $documentRoot, array $serverParams, TransferOptions $options = new TransferOptions(), int $maxHostConnections = PHP_INT_MAX): Connection
    {
        $secret = bin2hex(random_bytes(16));
        $connection = new HttpConnection($request, $secret, $options);
        $directory = $this->getProcessDirectory();
        $process = new ServerProcess([
            $this->getPhpExecutable(),
            ...$this->getPhpOptions($directory, [
                // The other users of the machine can read a command line, and Windows limits the size of the environment
                'n5s_http_cli.context' => $directory->getPath(self::CONTEXT_FILE),
            ]),
            '-S', '127.0.0.1:0',
            '-t', $documentRoot,
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'router.php',
        ], $documentRoot, [
            // The server would start that many processes
            'PHP_CLI_SERVER_WORKERS' => false,
        ] + $this->env, $directory, self::hasShell());

        return $this->addWithProcess($connection, $process, [
            self::CONTEXT_FILE => self::serialize([
                'secret' => $secret,
                'script' => $script->realPath,
                // The one of the link when the script is a symbolic link, as for the other servers
                'directory' => dirname($documentRoot . $script->scriptName),
                'server' => $serverParams,
                'session' => $options->session === null ? null : $directory->getPath(self::SESSION_FILE),
            ]),
        ], $options, $maxHostConnections);
    }

    protected function connect(Connection $connection, ServerProcess $process): void
    {
        // PHP writes this line before any code of the script runs
        if (preg_match('#\(http://127\.0\.0\.1:(\d+)\) started#', $process->getErrorOutput(), $matches) === 1) {
            $connection->open((int) $matches[1]);
        }
    }

    /**
     * The server writes it in its log just before it closes the connection.
     */
    protected function isResponseSent(Connection $connection, ServerProcess $process): bool
    {
        return $connection->getSocket() !== null && str_contains($process->getErrorOutput(), $connection->getLocalAddress() . ' Closing');
    }

    protected function finish(Connection $connection, ServerProcess $process): void
    {
        if (is_file($process->directory->getPath(self::ABORTED_FILE))) {
            throw new TransportException('PHP gave up the response, which nobody read for too long.');
        }

        // An error of the server itself, which may close the connection without reading the whole body. Windows then drops
        // what it has received: the page of the error, or the whole response.
        $log = (string) strstr($process->getErrorOutput(), $connection->getLocalAddress() . ' [');
        $isServerError = preg_match('#^\S+ \[(\d{3})]: #', $log, $matches) === 1;

        if (! $connection->isStarted()) {
            if (! $isServerError) {
                throw new TransportException('PHP refused the request: ' . trim(str_replace($connection->secret, '', $process->getErrorOutput())));
            }

            $connection->receive(sprintf("HTTP/1.1 %d\r\n\r\n", $matches[1]));
        }

        $connection->finish($isServerError);
    }

    /**
     * Without the log of the server.
     */
    protected function getErrorOutput(Connection $connection, ServerProcess $process): string
    {
        $errorOutput = (string) preg_replace(
            '#\[[^]\r\n]{1,40}] (?:PHP \S+ Development Server \(\S+\) started|' . self::ADDRESS . ' (?:Accepted|Closing|Invalid request .*|\[\d+]: .*))\R#',
            '',
            $process->getErrorOutput()
        );

        return str_replace($connection->secret, '', $errorOutput);
    }

    /**
     * Whether a shell can watch PHP. The library works without one, as in the smallest containers.
     */
    private static function hasShell(): bool
    {
        // Silenced: open_basedir can forbid to look there
        return DIRECTORY_SEPARATOR === '/' && @is_executable(ServerProcess::SHELL);
    }

    private function getPhpExecutable(): string
    {
        return $this->phpExecutable ??= (new PhpExecutableFinder())->find() ?: throw new ConnectException('Could not find the PHP binary.');
    }
}
