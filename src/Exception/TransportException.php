<?php

declare(strict_types=1);

namespace n5s\HttpCli\Exception;

use RuntimeException;

/**
 * PHP could not be started, or gave no valid response.
 */
class TransportException extends RuntimeException
{
}
