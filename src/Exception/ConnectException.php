<?php

declare(strict_types=1);

namespace n5s\HttpCli\Exception;

/**
 * PHP ended before it could receive the request, or could not be reached. The script has not run: the request can be sent
 * again.
 */
final class ConnectException extends TransportException
{
}
