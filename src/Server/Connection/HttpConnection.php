<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server\Connection;

use InvalidArgumentException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Request\Url;

/**
 * A request to the built-in server, in HTTP.
 *
 * @internal
 */
final class HttpConnection extends Connection
{
    /**
     * The parser of the built-in server closes the connection without a word after that many bytes.
     */
    private const int MAX_HEAD_SIZE = 80 * 1024;

    /**
     * The methods that the built-in server of every supported PHP version knows.
     */
    private const array KNOWN_METHODS = [
        'GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL',
        'COPY', 'MOVE', 'LOCK', 'UNLOCK', 'REPORT', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'M-SEARCH', 'NOTIFY', 'SUBSCRIBE',
        'UNSUBSCRIBE', 'SEARCH', 'MKCALENDAR',
    ];

    /**
     * They describe how a client sends the body, which is decided here.
     */
    private const array TRANSFER_HEADERS = ['content-length', 'transfer-encoding', 'expect'];

    /**
     * @param string $secret First segment of the path. The server refuses a request without it.
     */
    public function __construct(
        Request $request,
        public readonly string $secret,
        TransferOptions $options,
    ) {
        parent::__construct($request, $options, new ResponseParser($request->method));

        $this->buffer = $this->getHead($request);

        if (strlen($this->buffer) > self::MAX_HEAD_SIZE) {
            throw new InvalidArgumentException(sprintf(
                'The request line and the headers must not be longer than %d bytes, %d given.',
                self::MAX_HEAD_SIZE,
                strlen($this->buffer)
            ));
        }
    }

    /**
     * @throws ConnectException
     */
    public function open(int $port): void
    {
        $this->connect('tcp://127.0.0.1:' . $port);
    }

    /**
     * The address by which the server names this connection in its log.
     */
    public function getLocalAddress(): string
    {
        $socket = $this->getSocket();

        return $socket === null ? '' : (string) stream_socket_get_name($socket, false);
    }

    protected function encode(string $data): string
    {
        return $data;
    }

    protected function decode(string $data): void
    {
        $this->receive($data);
    }

    private function getHead(Request $request): string
    {
        // The server answers with an error to a method it doesn't know. PHP treats PUT the same way: it doesn't parse the
        // body, and the script can read it. The script gets the real method with the server params.
        $method = in_array($request->method, self::KNOWN_METHODS, true) ? $request->method : 'PUT';
        $head = sprintf("%s /%s%s HTTP/1.1\r\n", $method, $this->secret, $request->getRequestTarget());

        if (! $request->hasHeader('Host')) {
            $head .= sprintf("Host: %s\r\n", Url::parse($request->url)->getHostHeader());
        }

        foreach ($request->headers as [$name, $value]) {
            if (! in_array(strtolower($name), self::TRANSFER_HEADERS, true)) {
                $head .= sprintf("%s: %s\r\n", $name, $value);
            }
        }

        if ($this->contentLength !== null) {
            $head .= sprintf("Content-Length: %d\r\n", $this->contentLength);
        }

        return $head . "\r\n";
    }
}
