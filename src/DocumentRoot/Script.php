<?php

declare(strict_types=1);

namespace n5s\HttpCli\DocumentRoot;

/**
 * The script a request runs.
 *
 * @internal
 */
final readonly class Script
{
    /**
     * @param string $realPath File to run, symbolic links resolved
     * @param string $scriptName Path of the script under the document root, as the request names it
     * @param string $pathInfo What follows the script in the request path, decoded
     */
    public function __construct(
        public string $realPath,
        public string $scriptName,
        public string $pathInfo = '',
    ) {
    }
}
