<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use InvalidArgumentException;
use n5s\HttpCli\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class ClientEdgeCasesTest extends AbstractHttpCliTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Create test PHP file
        $testFile = $this->testDocumentRoot . '/index.php';
        file_put_contents($testFile, '<?php echo "Test"; ?>');
    }

    // Constructor Edge Cases

    public function testConstructorWithEmptyDocumentRoot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The document root must not be empty.');

        new Client('');
    }

    public function testConstructorWithDocumentRootContainingSpecialCharacters(): void
    {
        $specialDir = $this->tempDir . '/special-chars_@#$%';
        mkdir($specialDir, 0755, true);

        $client = new Client($specialDir);
        $this->assertInstanceOf(Client::class, $client);
    }

    public function testConstructorWithNonExistentDocumentRoot(): void
    {
        // Non-existent document root should still work (constructor doesn't validate existence)
        $client = new Client('/non/existent/path');
        $this->assertInstanceOf(Client::class, $client);
    }

    // Request Method Edge Cases

    #[TestWith(['http://[invalid-url'])]
    #[TestWith(['ftp://localhost/index.php'])]
    #[TestWith(['index.php'])]
    public function testRequestWithInvalidUrl(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The URL must be a valid http or https URL');

        (new Client($this->testDocumentRoot))->request('GET', $url);
    }

    public function testRequestWithUrlContainingNullBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The URL must not contain a CR, LF or NUL character.');

        (new Client($this->testDocumentRoot))->request('GET', "http://localhost/index.php\0malicious");
    }

    public function testRequestWithVeryLongUrl(): void
    {
        $this->createTestFile('long', '<?php echo json_encode([
            "uri" => $_SERVER["REQUEST_URI"],
            "query_string" => $_SERVER["QUERY_STRING"],
            "get" => $_GET,
        ]);');

        $parameters = [];
        for ($i = 100; $i < 600; $i++) {
            $parameters['param' . $i] = str_repeat('v', 100);
        }
        $query = http_build_query($parameters);

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/long.php?' . $query);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'uri' => '/long.php?' . $query,
            'query_string' => $query,
            'get' => $parameters,
        ], json_decode($response->getContent(), true));
    }

    /**
     * PHP hands any token over to the script.
     */
    #[DataProvider('unknownHttpMethodProvider')]
    public function testRequestWithUnknownHttpMethods(string $method): void
    {
        $this->createTestFile('method', '<?php echo json_encode($_SERVER["REQUEST_METHOD"]);');

        $response = (new Client($this->testDocumentRoot))->request($method, 'http://localhost/method.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($method, json_decode($response->getContent(), true));
    }

    /**
     * A method that isn't a token could add a line to the request.
     */
    #[TestWith([''])]
    #[TestWith(['GET POST'])]
    #[TestWith(["GET / HTTP/1.1\r\nX: "])]
    public function testRequestWithInvalidHttpMethods(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid request method');

        (new Client($this->testDocumentRoot))->request($method, 'http://localhost/index.php');
    }

    public static function unknownHttpMethodProvider(): array
    {
        return [
            ['INVALID_METHOD'],
            ['G*ET'], // Special characters
            [str_repeat('A', 1000)], // Very long method
        ];
    }

    public function testRequestWithFilePathContainingPathTraversal(): void
    {
        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/../../../etc/passwd');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame("File not found.\n", $response->getContent());
    }

    public function testRequestWithSymlinkToPhpFile(): void
    {
        if (! function_exists('symlink')) {
            $this->markTestSkipped('Symlinks not supported on this platform');
        }

        $targetFile = $this->createTestFile('target', '<?php echo json_encode([
            "file" => basename(__FILE__),
            "script_name" => $_SERVER["SCRIPT_NAME"],
            "script_filename" => basename($_SERVER["SCRIPT_FILENAME"]),
        ]);');
        symlink($targetFile, $this->testDocumentRoot . '/symlink.php');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/symlink.php');

        // Only the script itself sees where the link leads
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'file' => 'target.php',
            'script_name' => '/symlink.php',
            'script_filename' => 'symlink.php',
        ], json_decode($response->getContent(), true));
    }

    // File System Edge Cases

    public function testRequestWithFileHavingNoReadPermissions(): void
    {
        $this->skipWhenFilePermissionsAreNotEnforced();

        $restrictedFile = $this->createTestFile('restricted', '<?php echo "Restricted";');
        chmod($restrictedFile, 0000); // No permissions

        try {
            $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/restricted.php');
        } finally {
            // Restore permissions for cleanup
            chmod($restrictedFile, 0644);
        }

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame("Access denied.\n", $response->getContent());
    }

    public function testRequestWithFileInSubdirectoryWithRestrictedPermissions(): void
    {
        $this->skipWhenFilePermissionsAreNotEnforced();

        $restrictedDir = $this->createDirectory('restricted');
        $this->createTestFile('restricted/file', '<?php echo "Restricted";');
        chmod($restrictedDir, 0000); // No permissions

        try {
            $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/restricted/file.php');
        } finally {
            // Restore permissions for cleanup
            chmod($restrictedDir, 0755);
        }

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame("File not found.\n", $response->getContent());
    }

    // URL Edge Cases

    /**
     * @param array{name: string, port: string, https: ?string} $expectedServer
     */
    #[DataProvider('edgeCaseUrlProvider')]
    public function testRequestWithEdgeCaseUrls(string $url, array $expectedServer, string $expectedUri = '/edge.php'): void
    {
        $this->createTestFile('edge', '<?php echo json_encode([
            "name" => $_SERVER["SERVER_NAME"],
            "port" => $_SERVER["SERVER_PORT"],
            "https" => $_SERVER["HTTPS"] ?? null,
            "uri" => $_SERVER["REQUEST_URI"],
            "query_string" => $_SERVER["QUERY_STRING"],
            "get" => $_GET,
        ]);');

        $response = (new Client($this->testDocumentRoot))->request('GET', $url);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            ...$expectedServer,
            'uri' => $expectedUri,
            'query_string' => '',
            'get' => [],
        ], json_decode($response->getContent(), true));
    }

    public static function edgeCaseUrlProvider(): array
    {
        $localhost = [
            'name' => 'localhost',
            'port' => '80',
            'https' => null,
        ];

        return [
            'explicit default port' => ['https://localhost:443/edge.php', [
                'name' => 'localhost',
                'port' => '443',
                'https' => 'on',
            ]],
            'IP address' => ['http://127.0.0.1/edge.php', [
                ...$localhost,
                'name' => '127.0.0.1',
            ]],
            'empty query' => ['http://localhost/edge.php?', $localhost, '/edge.php?'],
            'empty fragment' => ['http://localhost/edge.php#', $localhost],
            'port 0' => ['http://localhost:0/edge.php', [
                ...$localhost,
                'port' => '0',
            ]],
            'highest port' => ['http://localhost:65535/edge.php', [
                ...$localhost,
                'port' => '65535',
            ]],
        ];
    }

    private function skipWhenFilePermissionsAreNotEnforced(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('File permissions are not enforced');
        }
    }
}
