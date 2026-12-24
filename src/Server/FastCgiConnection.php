<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server;

use InvalidArgumentException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;

/**
 * A request to php-cgi, in FastCGI: records of eight bytes, which hold the type and the size of a content, then the
 * content.
 *
 * @see https://fastcgi-archives.github.io/FastCGI_Specification.html
 *
 * @internal
 */
final class FastCgiConnection extends Connection
{
    private const int VERSION = 1;

    private const int BEGIN_REQUEST = 1;

    private const int END_REQUEST = 3;

    private const int PARAMS = 4;

    private const int STDIN = 5;

    private const int STDOUT = 6;

    private const int STDERR = 7;

    /**
     * Role of a server that answers with a response
     */
    private const int RESPONDER = 1;

    /**
     * PHP runs one request at a time on a connection
     */
    private const int REQUEST_ID = 1;

    private const int HEADER_SIZE = 8;

    private const int MAX_CONTENT_SIZE = 65535;

    /**
     * Codes of the errors "no such file" and "connection refused", the last one on macOS and the BSDs, then on Linux
     */
    private const array NOT_LISTENING_ERRORS = [2, 61, 111];

    /**
     * Whether the record that ends the body is in the buffer
     */
    private bool $isBodyEnded = false;

    /**
     * The start of a record whose end has not arrived
     */
    private string $record = '';

    private string $stderr = '';

    private bool $isResponseSent = false;

    /**
     * @param array<string, string> $params What a web server tells PHP about the request
     * @throws InvalidArgumentException When FastCGI can't send them
     */
    public function __construct(Request $request, array $params, TransferOptions $options)
    {
        parent::__construct($request, $options, new ResponseParser($request->method, isStatusLineOptional: true));

        // PHP reads that many bytes, whatever arrives
        unset($params['CONTENT_LENGTH']);

        if ($this->contentLength !== null) {
            $params['CONTENT_LENGTH'] = (string) $this->contentLength;
        }

        // Without the flag that keeps the connection open after the request
        $this->buffer = self::createRecord(self::BEGIN_REQUEST, pack('nCx5', self::RESPONDER, 0)) . self::encodeParams($params);
    }

    /**
     * It does nothing when PHP doesn't listen yet: the file of the socket exists before.
     *
     * @param string $address As for stream_socket_client()
     * @throws ConnectException
     */
    public function open(string $address): void
    {
        // To silence the warning is not enough: the handler of an application gets it too, at each attempt
        set_error_handler(static fn (): bool => true);

        try {
            $this->connect($address);
        } catch (ConnectException $e) {
            if (! in_array($e->getCode(), self::NOT_LISTENING_ERRORS, true)) {
                throw $e;
            }
        } finally {
            restore_error_handler();
        }
    }

    public function isStarted(): bool
    {
        return $this->record !== '' || parent::isStarted();
    }

    /**
     * Whether PHP has sent the record that ends the response. It does once the script has ended.
     */
    public function isResponseSent(): bool
    {
        return $this->isResponseSent;
    }

    /**
     * What came with the response, without what the script wrote to php://stderr itself.
     */
    public function getStderr(): string
    {
        return $this->stderr;
    }

    protected function encode(string $data): string
    {
        if ($this->isBodyEnded) {
            return '';
        }

        // An empty record says that this is the end
        $this->isBodyEnded = $data === '';

        return implode('', array_map(
            static fn (string $content): string => self::createRecord(self::STDIN, $content),
            $data === '' ? [''] : str_split($data, self::MAX_CONTENT_SIZE)
        ));
    }

    protected function decode(string $data): void
    {
        $data = $this->record . $data;
        $offset = 0;

        // A callback can give up the request
        while (! $this->isClosed() && strlen($data) - $offset > 0) {
            if ($this->isResponseSent) {
                throw new TransportException('PHP sent something after the end of the response.');
            }

            // Kept before the content is given: a callback can throw
            $this->record = '';
            /** @var array{version: int, type: int, id: int, length: int, padding: int}|false $header */
            $header = strlen($data) - $offset < self::HEADER_SIZE ? false : unpack('Cversion/Ctype/nid/nlength/Cpadding', $data, $offset);

            if ($header !== false && ($header['version'] !== self::VERSION || $header['id'] !== self::REQUEST_ID || ! in_array($header['type'], [self::STDOUT, self::STDERR, self::END_REQUEST], true))) {
                throw new TransportException('PHP sent an invalid FastCGI record.');
            }

            if ($header === false || strlen($data) - $offset < self::HEADER_SIZE + $header['length'] + $header['padding']) {
                $this->record = substr($data, $offset);

                break;
            }

            $content = substr($data, $offset + self::HEADER_SIZE, $header['length']);
            $offset += self::HEADER_SIZE + $header['length'] + $header['padding'];

            match ($header['type']) {
                self::STDOUT => $content === '' ? null : $this->receive($content),
                self::STDERR => $this->stderr = substr($this->stderr . $content, -ServerProcess::MAX_ERROR_OUTPUT_SIZE),
                self::END_REQUEST => $this->end($content),
            };
        }
    }

    /**
     * @throws TransportException
     */
    private function end(string $content): void
    {
        if (strlen($content) !== 8) {
            throw new TransportException('PHP sent an invalid FastCGI record.');
        }

        // After the exit code of the script, which says nothing about the response
        $status = ord($content[4]);

        if ($status !== 0) {
            throw new TransportException(sprintf('PHP refused the request, with the FastCGI status %d.', $status));
        }

        $this->isResponseSent = true;
        $this->isBodyEnded = true;
        $this->buffer = '';
        $socket = $this->getSocket();

        if ($socket !== null) {
            // PHP reads until the end of the connection, before it ends or takes another request. To close the socket is
            // not enough: a process started meanwhile has a copy of it. Silenced: PHP may have closed it. Not
            // STREAM_SHUT_RDWR, which does nothing on macOS.
            @stream_socket_shutdown($socket, STREAM_SHUT_WR);
        }
    }

    /**
     * @param array<string, string> $params
     */
    private static function encodeParams(array $params): string
    {
        $records = $content = '';

        foreach ($params as $name => $value) {
            $name = (string) $name;
            $pair = self::encodeLength(strlen($name)) . self::encodeLength(strlen($value)) . $name . $value;

            if (strlen($pair) > self::MAX_CONTENT_SIZE) {
                throw new InvalidArgumentException(sprintf('"%s" is too long for FastCGI: %d bytes with its name at most.', $name, self::MAX_CONTENT_SIZE));
            }

            // PHP reads the pairs of each record alone, whatever the specification says: a pair is never split
            if (strlen($content) + strlen($pair) > self::MAX_CONTENT_SIZE) {
                $records .= self::createRecord(self::PARAMS, $content);
                $content = '';
            }

            $content .= $pair;
        }

        if ($content !== '') {
            $records .= self::createRecord(self::PARAMS, $content);
        }

        return $records . self::createRecord(self::PARAMS, '');
    }

    private static function encodeLength(int $length): string
    {
        return $length < 128 ? chr($length) : pack('N', $length | 0x80000000);
    }

    private static function createRecord(int $type, string $content): string
    {
        return pack('CCnnCx', self::VERSION, $type, self::REQUEST_ID, strlen($content), 0) . $content;
    }
}
