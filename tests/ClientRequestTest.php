<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\RequestOptionsBuilder;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;

class ClientRequestTest extends AbstractHttpCliTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // What a request for another script must not run
        $this->createTestFile('index', '<?php echo "Hello World"; ?>');
    }

    // Request Method Tests with Different HTTP Methods

    #[DataProvider('httpMethodProvider')]
    public function testRequestWithDifferentHttpMethods(string $method): void
    {
        // Sent back in a header, since the response to a HEAD request has no body
        $this->createTestFile('method', '<?php header("X-Received-Method: " . $_SERVER["REQUEST_METHOD"]);');

        $response = (new Client($this->testDocumentRoot))->request($method, 'http://localhost/method.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertContains('X-Received-Method: ' . $method, $response->getHeaders());
    }

    public static function httpMethodProvider(): array
    {
        return [
            ['GET'],
            ['POST'],
            ['PUT'],
            ['DELETE'],
            ['PATCH'],
            ['HEAD'],
            ['OPTIONS'],
        ];
    }

    // URL Parsing Tests

    public function testRequestWithQueryParameters(): void
    {
        $this->createUrlEchoFile('query');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/query.php?param1=value1&param2=value2');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'uri' => '/query.php?param1=value1&param2=value2',
            'query_string' => 'param1=value1&param2=value2',
            'get' => [
                'param1' => 'value1',
                'param2' => 'value2',
            ],
        ], json_decode($response->getContent(), true));
    }

    public function testRequestWithFragment(): void
    {
        $this->createUrlEchoFile('fragment');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/fragment.php?param=value#section1');

        // A fragment is never sent to the server
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'uri' => '/fragment.php?param=value',
            'query_string' => 'param=value',
            'get' => [
                'param' => 'value',
            ],
        ], json_decode($response->getContent(), true));
    }

    public function testRequestWithPort(): void
    {
        $this->createTestFile('port', '<?php echo json_encode([
            "host" => $_SERVER["HTTP_HOST"],
            "name" => $_SERVER["SERVER_NAME"],
            // An integer for now, PHP gives a string
            "port" => (int) $_SERVER["SERVER_PORT"],
        ]);');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost:8080/port.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'host' => 'localhost:8080',
            'name' => 'localhost',
            'port' => 8080,
        ], json_decode($response->getContent(), true));
    }

    // File Path Resolution Tests

    public function testRequestUpdatesFilePathForPhpExtension(): void
    {
        $this->createTestFile('custom', '<?php echo json_encode([
            "file" => basename(__FILE__),
            "script_name" => $_SERVER["SCRIPT_NAME"],
            "uri" => $_SERVER["REQUEST_URI"],
        ]);');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/custom.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'file' => 'custom.php',
            'script_name' => '/custom.php',
            'uri' => '/custom.php',
        ], json_decode($response->getContent(), true));
    }

    // Options Tests

    public function testRequestWithEmptyOptions(): void
    {
        $this->createTestFile('empty-options', '<?php echo json_encode([
            "get" => $_GET,
            "post" => $_POST,
            "cookie" => $_COOKIE,
            "files" => $_FILES,
            "input" => file_get_contents("php://input"),
            "content_type" => $_SERVER["CONTENT_TYPE"] ?? null,
        ]);');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/empty-options.php?from=url', RequestOptions::empty());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'get' => [
                'from' => 'url',
            ],
            'post' => [],
            'cookie' => [],
            'files' => [],
            'input' => '',
            'content_type' => null,
        ], json_decode($response->getContent(), true));
    }

    public function testRequestReturnsStatusAndHeadersOfTheScript(): void
    {
        $this->createTestFile('headers', '<?php
            http_response_code(201);
            header("Content-Type: text/plain; charset=UTF-8");
            header("X-Tag: one");
            header("X-Tag: two", false);
            echo "Content with headers";
        ');

        $client = new Client($this->testDocumentRoot, server: new BuiltInServer(phpOptions: ['-d', 'expose_php=0']));
        $response = $client->request('GET', 'http://localhost/headers.php');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([
            'Content-Type: text/plain; charset=UTF-8',
            'X-Tag: one',
            'X-Tag: two',
        ], $response->getHeaders());
        $this->assertSame('Content with headers', $response->getContent());
    }

    public function testHeaderNameMadeOfDigits(): void
    {
        $this->createTestFile('index', '<?php echo json_encode($_SERVER["HTTP_123"] ?? null);');

        // PHP turns this array key into an integer
        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/', new RequestOptions(headers: [
            '123' => 'x',
        ]));

        $this->assertSame('x', json_decode($response->getContent(), true));
    }

    public function testRequestWithSeveralValuesForOneHeader(): void
    {
        $this->createTestFile('header', '<?php echo $_SERVER["HTTP_X_MULTI"];');

        $response = (new Client($this->testDocumentRoot))->request('GET', '/header.php', new RequestOptions(headers: [
            'X-Multi' => ['a', 'b'],
        ]));

        $this->assertSame('a, b', $response->getContent());
    }

    // Multipart / File Upload Tests

    public function testRequestWithSingleFileUpload(): void
    {
        $this->createTestFile('upload', '<?php
            $file = $_FILES["document"];
            echo json_encode([
                "name" => $file["name"],
                "full_path" => $file["full_path"],
                "type" => $file["type"],
                "size" => $file["size"],
                "error" => $file["error"],
                "contents" => file_get_contents($file["tmp_name"]),
            ]);
        ');

        $options = (new RequestOptionsBuilder())
            ->multipart([
                [
                    'name' => 'document',
                    'contents' => 'Hello, this is file content!',
                    'filename' => 'test.txt',
                ],
            ])
            ->build();

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/upload.php', $options);

        $this->assertSame([
            'name' => 'test.txt',
            'full_path' => 'test.txt',
            'type' => 'text/plain',
            'size' => 28,
            'error' => UPLOAD_ERR_OK,
            'contents' => 'Hello, this is file content!',
        ], json_decode($response->getContent(), true));
    }

    public function testRequestWithMultipleFileUploads(): void
    {
        $this->createTestFile('multi-upload', '<?php
            echo json_encode(array_map(
                fn (array $file) => [$file["name"], file_get_contents($file["tmp_name"])],
                $_FILES
            ));
        ');

        $options = (new RequestOptionsBuilder())
            ->multipart([
                [
                    'name' => 'file1',
                    'contents' => 'First file content',
                    'filename' => 'first.txt',
                ],
                [
                    'name' => 'file2',
                    'contents' => 'Second file content',
                    'filename' => 'second.txt',
                ],
            ])
            ->build();

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/multi-upload.php', $options);

        $this->assertSame([
            'file1' => ['first.txt', 'First file content'],
            'file2' => ['second.txt', 'Second file content'],
        ], json_decode($response->getContent(), true));
    }

    public function testRequestWithMixedMultipartData(): void
    {
        $this->createTestFile('mixed-upload', '<?php
            echo json_encode([
                "post" => $_POST,
                "files" => array_map(fn (array $file) => $file["name"], $_FILES),
            ]);
        ');

        $options = (new RequestOptionsBuilder())
            ->multipart([
                [
                    'name' => 'title',
                    'contents' => 'My Document',
                ],
                [
                    'name' => 'description',
                    'contents' => 'A test document',
                ],
                [
                    'name' => 'attachment',
                    'contents' => 'File contents here',
                    'filename' => 'document.pdf',
                ],
            ])
            ->build();

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/mixed-upload.php', $options);

        $this->assertSame([
            'post' => [
                'title' => 'My Document',
                'description' => 'A test document',
            ],
            'files' => [
                'attachment' => 'document.pdf',
            ],
        ], json_decode($response->getContent(), true));
    }

    public function testRequestWithFileUploadMimeType(): void
    {
        $this->createTestFile('mime-upload', '<?php echo $_FILES["image"]["type"];');

        $options = (new RequestOptionsBuilder())
            ->multipart([
                [
                    'name' => 'image',
                    'contents' => 'fake image data',
                    'filename' => 'photo.jpg',
                    'headers' => [
                        'Content-Type' => 'image/jpeg',
                    ],
                ],
            ])
            ->build();

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/mime-upload.php', $options);

        $this->assertSame('image/jpeg', $response->getContent());
    }

    public function testFileUploadMimeTypeIsDetectedFromContents(): void
    {
        $this->createTestFile('mime-upload', '<?php echo $_FILES["image"]["type"];');

        // A PNG signature and IHDR chunk, without a Content-Type header
        $png = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x02\x00\x00\x00\x90wS\xde";
        $options = (new RequestOptionsBuilder())
            ->multipart([
                [
                    'name' => 'image',
                    'contents' => $png,
                    'filename' => 'pixel.png',
                ],
            ])
            ->build();

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/mime-upload.php', $options);

        $this->assertSame('image/png', $response->getContent());
    }

    public function testUploadedFileCanBeMovedWithMoveUploadedFile(): void
    {
        $destination = $this->tempDir . '/moved.txt';
        $this->createTestFile('move-upload', '<?php
            $file = $_FILES["document"];
            echo json_encode([
                "is_uploaded" => is_uploaded_file($file["tmp_name"]),
                "moved" => move_uploaded_file($file["tmp_name"], $_POST["destination"]),
                "moved_again" => move_uploaded_file($file["tmp_name"], $_POST["destination"] . ".2"),
            ]);
        ');

        $options = (new RequestOptionsBuilder())
            ->multipart([
                [
                    'name' => 'destination',
                    'contents' => $destination,
                ],
                [
                    'name' => 'document',
                    'contents' => 'Uploaded content',
                    'filename' => 'test.txt',
                ],
            ])
            ->build();

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/move-upload.php', $options);

        $this->assertSame([
            'is_uploaded' => true,
            'moved' => true,
            'moved_again' => false,
        ], json_decode($response->getContent(), true));
        $this->assertSame('Uploaded content', file_get_contents($destination));
    }

    public function testOnlyRequestUploadsCountAsUploadedFiles(): void
    {
        $this->createTestFile('not-upload', '<?php
            $target = __DIR__ . "/copy.php";
            echo json_encode([
                "is_uploaded" => is_uploaded_file(__FILE__),
                "moved" => move_uploaded_file(__FILE__, $target),
                "still_there" => file_exists(__FILE__),
            ]);
        ');

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/not-upload.php');

        $this->assertSame([
            'is_uploaded' => false,
            'moved' => false,
            'still_there' => true,
        ], json_decode($response->getContent(), true));
    }

    /**
     * Create a script that prints what it received of the URL.
     */
    private function createUrlEchoFile(string $name): void
    {
        $this->createTestFile($name, '<?php echo json_encode([
            "uri" => $_SERVER["REQUEST_URI"],
            "query_string" => $_SERVER["QUERY_STRING"],
            "get" => $_GET,
        ]);');
    }

    public function testTheResponseHasTheErrorOutput(): void
    {
        $this->createTestFile('index', '<?php file_put_contents("php://stderr", "message");');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/');

        $this->assertSame('message', $response->getErrorOutput());
    }

    public function testAResponseWithoutAScriptHasAnEmptySession(): void
    {
        file_put_contents($this->testDocumentRoot . '/a.txt', 'text');
        $client = new Client($this->testDocumentRoot, staticFiles: new StaticFiles());

        $file = $client->request('get', 'http://localhost/a.txt');
        $missing = $client->request('HEAD', 'http://localhost/missing.php');

        $this->assertSame(['text', 'OK', []], [$file->getContent(), $file->getReasonPhrase(), $file->getSession()]);
        $this->assertSame(['', 'Not Found', []], [$missing->getContent(), $missing->getReasonPhrase(), $missing->getSession()]);
    }
}
