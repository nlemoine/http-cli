<?php

declare(strict_types=1);

namespace n5s\HttpCli\Exception;

use RuntimeException;

/**
 * The script exists, but PHP can't read it. A web server answers with a 403.
 *
 * @internal
 */
final class ScriptNotReadableException extends RuntimeException
{
    public function __construct(string $path)
    {
        parent::__construct(sprintf('The script "%s" is not readable.', $path));
    }
}
