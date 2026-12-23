<?php

declare(strict_types=1);

namespace n5s\HttpCli\Exception;

use RuntimeException;

/**
 * There is no such script in the document root. A web server answers with a 404.
 *
 * @internal
 */
final class ScriptNotFoundException extends RuntimeException
{
    public function __construct(string $path)
    {
        parent::__construct(sprintf('The script "%s" does not exist in the document root.', $path));
    }
}
