<?php

declare(strict_types=1);

namespace n5s\HttpCli\Runtime;

use Closure;

/**
 * Runs a callback after the script's shutdown functions and destructors.
 *
 * PHP still calls the destructors after an exit(), but no longer does after a fatal error: a callback that didn't run
 * means that the script was cut short. Only an object that a destructor creates after this one can still have its own
 * destructor called later.
 */
final class LastDestructor
{
    /**
     * Keeps the object until PHP calls the destructors.
     *
     * @phpstan-ignore property.onlyWritten
     */
    private static ?self $instance = null;

    private function __construct(
        private readonly Closure $callback,
        private readonly bool $isLast
    ) {
    }

    public function __destruct()
    {
        if ($this->isLast) {
            ($this->callback)();

            return;
        }

        // PHP calls the destructors in the order of its list of objects, where a new object takes the place of one that
        // is gone: this one may come before those of the script. Not once PHP is calling them: an object created now
        // goes to the end of the list.
        self::$instance = new self($this->callback, true);
    }

    /**
     * To call from a shutdown function: after a fatal error, PHP skips the destructors of the objects created before it.
     */
    public static function register(Closure $callback): void
    {
        self::$instance = new self($callback, false);
    }
}
