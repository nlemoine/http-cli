<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use n5s\HttpCli\Server\Process\TemporaryDirectory;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * A PHP-FPM that the tests start, with its own configuration. It ends with this object, and no other one is touched.
 */
final class PhpFpmPool
{
    /**
     * Ends PHP-FPM once the standard input is closed: the system does it too when a signal kills the tests. Only the main
     * process can stop the others.
     */
    private const string COMMAND = 'exec 3<&0; "$@" 3<&- & read -r line <&3; kill $!; wait $!';

    /**
     * @var array<string, self>
     */
    private static array $sharedPools = [];

    /**
     * Value of the "listen" directive
     */
    public readonly string $address;

    private readonly TemporaryDirectory $directory;

    private readonly Process $process;

    private readonly InputStream $input;

    /**
     * @param list<string> $phpOptions
     * @param int $maxChildren Requests that can run at the same time
     * @param string|null $address Null for a socket in the directory of the pool
     */
    public function __construct(string $executable, array $phpOptions = [], int $maxChildren = 1, ?string $address = null)
    {
        $this->directory = new TemporaryDirectory(realpath(sys_get_temp_dir()) . '/http-cli-fpm-' . bin2hex(random_bytes(4)));
        $this->directory->create();
        $this->address = $address ?? $this->directory->getPath('s');
        // As root in a container
        $isRoot = function_exists('posix_getuid') && posix_getuid() === 0;
        $this->directory->write('conf', implode("\n", [
            '[global]',
            'error_log = ' . $this->directory->getPath('log'),
            '[tests]',
            ...($isRoot ? ['user = root', 'group = root'] : []),
            'listen = ' . $this->address,
            'pm = static',
            'pm.max_children = ' . $maxChildren,
            '',
        ]));

        $this->input = new InputStream();
        $this->process = new Process([
            '/bin/sh', '-c', self::COMMAND, 'sh', $executable, '-F', ...($isRoot ? ['-R'] : []), '-y', $this->directory->getPath('conf'),
            '-d', 'session.save_path=' . $this->directory->path, ...$phpOptions,
        ], input: $this->input, timeout: null);
        $this->process->start();

        $target = (str_starts_with($this->address, '/') ? 'unix://' : 'tcp://') . $this->address;

        for ($end = microtime(true) + 30; ($socket = @stream_socket_client($target)) === false;) {
            if (microtime(true) > $end) {
                $message = $this->process->getErrorOutput() . @file_get_contents($this->directory->getPath('log'));
                $this->stop();

                throw new RuntimeException('PHP-FPM does not listen: ' . $message);
            }

            usleep(2000);
        }

        fclose($socket);
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * The same pool for all the tests that need these options, whatever their class: it takes some time to start.
     *
     * @param list<string> $phpOptions
     */
    public static function getShared(string $executable, array $phpOptions = []): self
    {
        if (self::$sharedPools === []) {
            // Before PHP destroys the objects in any order: the one of the shell would be stopped alone
            register_shutdown_function(static function (): void {
                self::$sharedPools = [];
            });
        }

        return self::$sharedPools[serialize([$executable, $phpOptions])] ??= new self($executable, $phpOptions, maxChildren: 4);
    }

    private function stop(): void
    {
        $this->input->close();
        // Not stop(): the signal would kill the shell before it can stop PHP-FPM
        $this->process->wait();
        $this->directory->remove();
    }
}
