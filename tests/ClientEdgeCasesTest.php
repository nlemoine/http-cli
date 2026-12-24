<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use InvalidArgumentException;
use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptionsBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;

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

    public function testRequestWithMalformedUrl(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Invalid URI: Host is malformed.');

        (new Client($this->testDocumentRoot))->request('GET', 'http://[invalid-url');
    }

    public function testRequestWithUrlContainingNullBytes(): void
    {
        $this->createTestFile('front', '<?php echo "Front controller";');

        $response = (new Client($this->testDocumentRoot, 'front.php'))->request('GET', "http://localhost/index.php\0malicious");

        // The path doesn't end with ".php"
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Front controller', $response->getContent());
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
     * Refusing a method is up to the web server: PHP hands any value over to the script.
     */
    #[DataProvider('invalidHttpMethodProvider')]
    public function testRequestWithInvalidHttpMethods(string $method): void
    {
        $this->createTestFile('method', '<?php echo json_encode($_SERVER["REQUEST_METHOD"]);');

        $response = (new Client($this->testDocumentRoot))->request($method, 'http://localhost/method.php');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($method, json_decode($response->getContent(), true));
    }

    public static function invalidHttpMethodProvider(): array
    {
        return [
            [''],
            ['INVALID_METHOD'],
            ['GET POST'], // Space in method
            ['G*ET'], // Special characters
            [str_repeat('A', 1000)], // Very long method
        ];
    }

    public function testRequestWithFilePathContainingPathTraversal(): void
    {
        $this->createTestFile('front', '<?php echo json_encode([
            "script_name" => $_SERVER["SCRIPT_NAME"],
            "uri" => $_SERVER["REQUEST_URI"],
        ]);');

        $response = (new Client($this->testDocumentRoot, 'front.php'))->request('GET', 'http://localhost/../../../etc/passwd');

        // The front controller gets it, like any path that isn't a script
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'script_name' => '/front.php',
            'uri' => '/../../../etc/passwd',
        ], json_decode($response->getContent(), true));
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

    // Note: globalsHandler feature was removed from Client
    // Tests for that feature have been removed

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

        // PHP answers with a 403, the client with a 500 for now: only what they agree on is checked
        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertStringNotContainsString('Restricted', $response->getContent());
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

    // Memory and Resource Edge Cases
    // Note: testRequestWithVeryLargeGlobalsData was removed as globalsHandler feature no longer exists

    // URL Edge Cases

    /**
     * @param array{name: string, port: int, https: ?string} $expectedServer
     */
    #[DataProvider('edgeCaseUrlProvider')]
    public function testRequestWithEdgeCaseUrls(string $url, array $expectedServer): void
    {
        $this->createTestFile('edge', '<?php echo json_encode([
            "name" => $_SERVER["SERVER_NAME"],
            // An integer for now, PHP gives a string
            "port" => (int) $_SERVER["SERVER_PORT"],
            "https" => $_SERVER["HTTPS"] ?? null,
            // PHP keeps the "?" of an empty query
            "uri" => rtrim($_SERVER["REQUEST_URI"], "?"),
            "query_string" => $_SERVER["QUERY_STRING"],
            "get" => $_GET,
        ]);');

        $response = (new Client($this->testDocumentRoot))->request('GET', $url);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            ...$expectedServer,
            'uri' => '/edge.php',
            'query_string' => '',
            'get' => [],
        ], json_decode($response->getContent(), true));
    }

    public static function edgeCaseUrlProvider(): array
    {
        $localhost = [
            'name' => 'localhost',
            'port' => 80,
            'https' => null,
        ];

        return [
            'explicit default port' => ['https://localhost:443/edge.php', [
                'name' => 'localhost',
                'port' => 443,
                'https' => 'on',
            ]],
            'IP address' => ['http://127.0.0.1/edge.php', [
                ...$localhost,
                'name' => '127.0.0.1',
            ]],
            'empty query' => ['http://localhost/edge.php?', $localhost],
            'empty fragment' => ['http://localhost/edge.php#', $localhost],
            // The scheme isn't validated: anything but https is plain HTTP
            'other scheme' => ['ftp://localhost/edge.php', $localhost],
            'port 0' => ['http://localhost:0/edge.php', [
                ...$localhost,
                'port' => 0,
            ]],
            'highest port' => ['http://localhost:65535/edge.php', [
                ...$localhost,
                'port' => 65535,
            ]],
        ];
    }

    // Options Edge Cases

    public function testRequestWithUnknownOptions(): void
    {
        $this->createTestFile('extras', '<?php echo json_encode([
            "get" => $_GET,
            "post" => $_POST,
            "cookie" => $_COOKIE,
            "server" => array_filter(array_keys($_SERVER), fn ($key) => stripos($key, "unknown") !== false),
        ]);');

        $options = (new RequestOptionsBuilder())
            ->timeout(30)
            ->extra('unknown_option', 'value')
            ->extra('another_unknown', true)
            ->build();

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/extras.php?known=1', $options);

        // The client ignores the extras, the script never sees them
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'get' => [
                'known' => '1',
            ],
            'post' => [],
            'cookie' => [],
            'server' => [],
        ], json_decode($response->getContent(), true));
        $this->assertSame(30.0, $response->getProcess()->getTimeout());
    }

    private function skipWhenFilePermissionsAreNotEnforced(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('File permissions are not enforced');
        }
    }
}
