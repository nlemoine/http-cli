<?php

declare(strict_types=1);

namespace n5s\HttpCli\Server\Connection;

use InvalidArgumentException;
use n5s\HttpCli\Exception\ConnectException;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;

/**
 * A request to php-cgi or PHP-FPM, in FastCGI: records of eight bytes, which hold the type and the size of a content,
 * then the content.
 *
 * @see https://fastcgi-archives.github.io/FastCGI_Specification.html
 *
 * @internal
 */
final class FastCgiConnection extends Connection
{
    /**
     * Bytes that the system takes for the path of a Unix socket, without the NUL byte. PHP cuts a longer one.
     */
    public const int MAX_SOCKET_PATH_LENGTH = PHP_OS_FAMILY === 'Linux' ? 107 : 103;

    /**
     * Bytes kept of the error output that comes with the response: the last ones
     */
    public const int MAX_STDERR_SIZE = 1024 * 1024;

    /**
     * What it takes to tell PHP that everything is sent. Some hosts disable it.
     */
    public const array FUNCTIONS = ['stream_socket_shutdown'];

    private const int VERSION = 1;

    private const int BEGIN_REQUEST = 1;

    private const int END_REQUEST = 3;

    private const int PARAMS = 4;

    private const int STDIN = 5;

    private const int STDOUT = 6;

    private const int STDERR = 7;

    private const int GET_VALUES = 9;

    private const int GET_VALUES_RESULT = 10;

    /**
     * Role of a server that answers with a response
     */
    private const int RESPONDER = 1;

    /**
     * Flag of a connection that PHP keeps open after the request
     */
    private const int KEEP_CONNECTION = 1;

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
     * Seconds left to a process that has nothing to do to say that it is there. Nothing else goes on meanwhile, but only a
     * process that something has suspended needs more than an instant.
     */
    private const int ANSWER_TIMEOUT = 1;

    /**
     * Bytes of the body that were not in the buffer yet
     */
    private int $remainingLength;

    /**
     * Whether the record that ends the body is in the buffer
     */
    private bool $isBodyEnded = false;

    /**
     * Whether PHP was told that nothing else will come
     */
    private bool $isInputEnded = false;

    /**
     * The start of a record whose end has not arrived
     */
    private string $record = '';

    private string $stderr = '';

    private bool $isResponseSent = false;

    /**
     * @param array<string, string> $params What a web server tells PHP about the request
     * @param bool $isServerKept Whether PHP gets other requests, on other connections
     * @throws InvalidArgumentException When FastCGI can't send them
     */
    public function __construct(
        Request $request,
        array $params,
        TransferOptions $options,
        private readonly bool $isServerKept = false
    ) {
        parent::__construct($request, $options, new ResponseParser($request->method, isStatusLineOptional: true));

        // PHP reads that many bytes, whatever arrives
        unset($params['CONTENT_LENGTH']);

        if ($this->contentLength !== null) {
            $params['CONTENT_LENGTH'] = (string) $this->contentLength;
        }

        $this->buffer = self::createRecord(self::BEGIN_REQUEST, pack('nCx5', self::RESPONDER, $isServerKept ? self::KEEP_CONNECTION : 0)) . self::encodeParams($params);
        $this->remainingLength = (int) $this->contentLength;

        if ($this->remainingLength === 0) {
            $this->buffer .= $this->encode('');
        }
    }

    /**
     * It does nothing when PHP doesn't listen yet, the file of the socket exists before, or when it no longer does.
     *
     * @param string $address As for stream_socket_client()
     * @param bool $mustListen Whether this is an error too, because nothing is starting
     * @throws ConnectException
     */
    public function open(string $address, bool $mustListen = false): void
    {
        // To silence the warning is not enough: the handler of an application gets it too, at each attempt
        set_error_handler(static fn (): bool => true);

        try {
            $this->connect($address);

            // The system accepts the connection for a process that is about to end, and nobody could tell whether the script
            // has run. With an answer, PHP is there, and waits for the request on this connection.
            if ($this->isServerKept && $this->isPhp() !== true) {
                $this->disconnect();
            }
        } catch (ConnectException $e) {
            if ($mustListen || ! in_array($e->getCode(), self::NOT_LISTENING_ERRORS, true)) {
                throw $e;
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Ask PHP for none of its settings: it does nothing else than the answer. Before the request is sent.
     *
     * @return bool|null False when another program listens there, null when nothing answers: all the processes of PHP are
     *                   busy, or it is a program that waits for something else
     */
    public function isPhp(): ?bool
    {
        $socket = $this->getSocket();
        // PHP skips the padding of the record. With the end of a line, a web server knows that this is not a request: some
        // of them say nothing before it.
        $question = self::createRecord(self::GET_VALUES, '', 0, "\r\n\r\n\r\n\r\n");

        if ($socket === null || @fwrite($socket, $question) !== strlen($question)) {
            return false;
        }

        // Not stream_select(), which can't wait for this socket when the current process has more than a thousand open files
        stream_set_blocking($socket, true);
        stream_set_timeout($socket, self::ANSWER_TIMEOUT);
        $answer = @fread($socket, self::HEADER_SIZE);
        stream_set_blocking($socket, false);

        if (stream_get_meta_data($socket)['timed_out']) {
            return null;
        }

        return $answer === self::createRecord(self::GET_VALUES_RESULT, '', 0);
    }

    /**
     * It ends our side of the connection once everything is sent: PHP reads until there, before it ends or takes another
     * request. Not later, once the response is there: on macOS, a process that starts to read at the very moment of the end
     * can wait forever.
     */
    public function write(): void
    {
        parent::write();
        $socket = $this->getSocket();

        if ($socket === null || $this->isInputEnded || $this->isSending()) {
            return;
        }

        $this->isInputEnded = true;
        // To close the socket is not enough: a process started meanwhile has a copy of it. Silenced: PHP may have closed it.
        // Not STREAM_SHUT_RDWR, which does nothing on macOS.
        @stream_socket_shutdown($socket, STREAM_SHUT_WR);
    }

    /**
     * End both sides of the connection, so that PHP doesn't wait for the programs that have a copy of the socket.
     */
    public function shutdown(): void
    {
        $socket = $this->getSocket();

        if ($socket !== null) {
            // On macOS, it returns false when our side has ended already, and ends the other one all the same
            @stream_socket_shutdown($socket, STREAM_SHUT_RDWR);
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
     * PHP closes its side of the connection once it has freed the memory of the request and removed its uploads. The one of
     * a copy that the script has made with pcntl_fork() stays open: PHP may then not have ended the request.
     */
    public function isServerReady(): ?bool
    {
        return $this->isServerKept ? $this->isResponseSent && $this->isEnded() : null;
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

        $contents = $data === '' ? [] : str_split($data, self::MAX_CONTENT_SIZE);
        $this->remainingLength -= strlen($data);

        if ($this->remainingLength <= 0 || $data === '') {
            // An empty record says that this is the end
            $this->isBodyEnded = true;
            $contents[] = '';
        }

        return implode('', array_map(static fn (string $content): string => self::createRecord(self::STDIN, $content), $contents));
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
                self::STDERR => $this->stderr = substr($this->stderr . $content, -self::MAX_STDERR_SIZE),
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

    /**
     * @param int $id 0 for a record that is not about a request
     * @param string $padding Bytes that nobody reads
     */
    private static function createRecord(int $type, string $content, int $id = self::REQUEST_ID, string $padding = ''): string
    {
        return pack('CCnnCx', self::VERSION, $type, $id, strlen($content), strlen($padding)) . $content . $padding;
    }
}
