<?php

declare(strict_types=1);

namespace n5s\HttpCli\Exception;

use RuntimeException;

/**
 * PHP could not be started, or gave no valid response.
 */
class TransportException extends RuntimeException
{
    private ?string $errorOutput = null;

    /**
     * What PHP and the script wrote to the error output before the request failed.
     */
    public function getErrorOutput(): string
    {
        return $this->errorOutput ?? '';
    }

    /**
     * It can be done once: a callback can throw the exception of another request.
     *
     * @internal
     */
    public function setErrorOutput(string $errorOutput): void
    {
        $this->errorOutput ??= $errorOutput;
    }
}
