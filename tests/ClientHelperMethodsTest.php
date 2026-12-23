<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\GlobalsHandler;
use n5s\HttpCli\Request\RequestOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

class ClientHelperMethodsTest extends AbstractHttpCliTestCase
{
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        // Create test PHP file
        $testFile = $this->testDocumentRoot . '/index.php';
        file_put_contents($testFile, '<?php echo "Test"; ?>');

        $this->client = new Client($this->testDocumentRoot);
    }

    // Private Method Testing using Reflection

    /**
     * Test the getGlobals private method using reflection
     */
    public function testGetGlobalsMethod(): void
    {
        $reflection = new ReflectionClass($this->client);
        $method = $reflection->getMethod('getGlobals');

        // Create a request with various parameters
        $request = Request::create(
            'http://localhost/test.php?param1=value1&param2=value2',
            'POST',
            [
                'post_param' => 'post_value',
            ],
            [
                'cookie_name' => 'cookie_value',
            ],
            [],
            [
                'HTTP_ACCEPT' => 'text/html',
                'HTTP_USER_AGENT' => 'Test Agent',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'CONTENT_LENGTH' => '20',
            ]
        );

        $globals = $method->invoke($this->client, $request);

        // Test structure
        $this->assertIsArray($globals);
        $this->assertArrayHasKey('_ENV', $globals);
        $this->assertArrayHasKey('_GET', $globals);
        $this->assertArrayHasKey('_POST', $globals);
        $this->assertArrayHasKey('_COOKIE', $globals);
        $this->assertArrayHasKey('_FILES', $globals);
        $this->assertArrayHasKey('_SESSION', $globals);
        $this->assertArrayHasKey('_SERVER', $globals);
        // Built by the script's own PHP process, from its ini, unless a globals handler changes it
        $this->assertArrayNotHasKey('_REQUEST', $globals);

        // Test GET parameters
        $this->assertEquals([
            'param1' => 'value1',
            'param2' => 'value2',
        ], $globals['_GET']);

        // Test POST parameters
        $this->assertEquals([
            'post_param' => 'post_value',
        ], $globals['_POST']);

        // Test COOKIE parameters
        $this->assertEquals([
            'cookie_name' => 'cookie_value',
        ], $globals['_COOKIE']);

        // Test SERVER parameters from headers
        $this->assertEquals('text/html', $globals['_SERVER']['HTTP_ACCEPT']);
        $this->assertEquals('Test Agent', $globals['_SERVER']['HTTP_USER_AGENT']);
        $this->assertEquals('application/x-www-form-urlencoded', $globals['_SERVER']['CONTENT_TYPE']);
        $this->assertEquals('20', $globals['_SERVER']['CONTENT_LENGTH']);

        // Test QUERY_STRING generation
        $this->assertStringContainsString('param1=value1', $globals['_SERVER']['QUERY_STRING']);
        $this->assertStringContainsString('param2=value2', $globals['_SERVER']['QUERY_STRING']);
    }

    public function testGetGlobalsWithSpecialHeaders(): void
    {
        $reflection = new ReflectionClass($this->client);
        $method = $reflection->getMethod('getGlobals');

        $request = Request::create(
            'http://localhost/test.php',
            'GET',
            [],
            [],
            [],
            [
                'HTTP_CONTENT_MD5' => 'md5hash',
                'HTTP_AUTHORIZATION' => 'Bearer token123',
                'HTTP_X_CUSTOM_HEADER' => 'custom-value',
            ]
        );

        $globals = $method->invoke($this->client, $request);

        // Special headers should be prefixed with HTTP_
        $this->assertEquals('Bearer token123', $globals['_SERVER']['HTTP_AUTHORIZATION']);
        $this->assertEquals('custom-value', $globals['_SERVER']['HTTP_X_CUSTOM_HEADER']);

        // CONTENT_MD5 is actually treated as regular header with HTTP_ prefix
        $this->assertArrayHasKey('HTTP_CONTENT_MD5', $globals['_SERVER']);
    }

    public function testGlobalsHandlerSeesRequestBuiltWithTheCurrentOrder(): void
    {
        $handler = new class() implements GlobalsHandler {
            /**
             * @var array<mixed>
             */
            public array $request = [];

            public function handle(array &$globals): void
            {
                $this->request = $globals['_REQUEST'];
            }
        };
        $client = new Client($this->testDocumentRoot, 'test.php', $handler);
        $method = (new ReflectionClass($client))->getMethod('getGlobals');

        $request = Request::create('http://localhost/test.php?from_get=1', 'POST', [
            'from_post' => '2',
        ]);

        $globals = $method->invoke($client, $request);

        // Built in this process, so with the request_order of the test runner, which every php.ini PHP ships and
        // PHP's own default set to include GET and POST (assertEquals ignores the key order)
        $this->assertEquals([
            'from_get' => '1',
            'from_post' => '2',
        ], $handler->request);
        // Not sent, since the handler left it unchanged
        $this->assertArrayNotHasKey('_REQUEST', $globals);
    }

    /**
     * Test the getPhpExecutable private method using reflection
     */
    public function testGetPhpExecutableMethod(): void
    {
        $reflection = new ReflectionClass($this->client);
        $method = $reflection->getMethod('getPhpExecutable');

        $phpExecutable = $method->invoke($this->client);

        $this->assertIsString($phpExecutable);
        $this->assertNotEmpty($phpExecutable);
        $this->assertStringContainsString('php', strtolower($phpExecutable));

        // Test memoization - should return same value on second call
        $phpExecutable2 = $method->invoke($this->client);
        $this->assertEquals($phpExecutable, $phpExecutable2);
    }

    // Test GlobalsHandler

    public function testGlobalsHandlerModifiesGlobals(): void
    {
        $handler = new class() implements GlobalsHandler {
            public function handle(array &$globals): void
            {
                $globals['_SERVER']['MY_CUSTOM_VAR'] = 'test_value';
                $globals['_ENV']['MY_CUSTOM_VAR'] = 'test_value';
            }
        };
        $client = new Client($this->testDocumentRoot, 'index.php', $handler);

        $reflection = new ReflectionClass($client);
        $method = $reflection->getMethod('getGlobals');

        $request = Request::create('http://localhost/test.php');
        $globals = $method->invoke($client, $request);

        $this->assertEquals('test_value', $globals['_SERVER']['MY_CUSTOM_VAR']);
        $this->assertEquals('test_value', $globals['_ENV']['MY_CUSTOM_VAR']);
    }

    public function testGlobalsHandlerInChildProcess(): void
    {
        $this->createTestFile('globals_handler', '<?php
            echo json_encode([
                "server" => $_SERVER["MY_CUSTOM_VAR"] ?? null,
            ]);
        ?>');

        $handler = new class() implements GlobalsHandler {
            public function handle(array &$globals): void
            {
                $globals['_SERVER']['MY_CUSTOM_VAR'] = 'test_value';
            }
        };
        $client = new Client($this->testDocumentRoot, 'globals_handler.php', $handler);

        $response = $client->request('GET', 'http://localhost/globals_handler.php');
        $data = json_decode($response->getContent(), true);

        $this->assertEquals('test_value', $data['server']);
    }

    public function testEnvFromGlobalsHandlerReachesTheScript(): void
    {
        $this->createTestFile('env_handler', '<?php echo json_encode($_ENV["MY_ENV_VAR"] ?? null);');

        $handler = new class() implements GlobalsHandler {
            public function handle(array &$globals): void
            {
                $globals['_ENV']['MY_ENV_VAR'] = 'env_value';
            }
        };
        $client = new Client($this->testDocumentRoot, 'env_handler.php', $handler);

        $response = $client->request('GET', 'http://localhost/env_handler.php');

        $this->assertSame('env_value', json_decode($response->getContent(), true));
    }

    public function testRequestSuperglobalReachesTheScript(): void
    {
        $this->createTestFile('request_global', '<?php echo json_encode($_REQUEST);');

        $client = new Client($this->testDocumentRoot, phpExecutable: $this->phpWithIni('-d request_order=GP'));
        $response = $client->request(
            'POST',
            'http://localhost/request_global.php?from_query=1',
            RequestOptions::create()->formParams([
                'from_post' => '2',
            ])->build()
        );

        $this->assertSame([
            'from_query' => '1',
            'from_post' => '2',
        ], json_decode($response->getContent(), true));
    }

    public function testUnserializableGlobalsThrow(): void
    {
        $handler = new class() implements GlobalsHandler {
            public function handle(array &$globals): void
            {
                $globals['_SERVER']['MY_CALLBACK'] = static fn (): null => null;
            }
        };
        $client = new Client($this->testDocumentRoot, 'index.php', $handler);

        try {
            $client->request('GET', 'http://localhost/index.php');
            $this->fail('The request should have failed');
        } catch (RuntimeException $e) {
            $this->assertSame("Failed to serialize globals data: Serialization of 'Closure' is not allowed", $e->getMessage());
            $this->assertInstanceOf(\Exception::class, $e->getPrevious());
            $this->assertSame("Serialization of 'Closure' is not allowed", $e->getPrevious()->getMessage());
        }
    }

    public function testNullGlobalsHandlerIsNoOp(): void
    {
        $client = new Client($this->testDocumentRoot, 'index.php', null);

        $reflection = new ReflectionClass($client);
        $method = $reflection->getMethod('getGlobals');

        $request = Request::create('http://localhost/test.php');
        $globals = $method->invoke($client, $request);

        // Should still produce valid globals without a handler
        $this->assertArrayHasKey('_SERVER', $globals);
        $this->assertArrayHasKey('_ENV', $globals);
    }

    /**
     * The script can write anything to the metadata file.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('invalidMetadataProvider')]
    public function testInvalidMetadataIsNeverASuccess(array $changes): void
    {
        $metadataFile = $this->tempDir . '/metadata';
        file_put_contents($metadataFile, serialize([
            'status' => 200,
            'headers' => ['X-Custom: value'],
            'session' => 'a:0:{}',
            'complete' => true,
            ...$changes,
        ]));

        $method = (new ReflectionClass($this->client))->getMethod('readMetadata');

        $this->assertSame([500, [], []], $method->invoke($this->client, $metadataFile, 0));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidMetadataProvider(): iterable
    {
        yield 'status that is not an integer' => [[
            'status' => '200',
        ]];
        yield 'headers that are not an array' => [[
            'headers' => 'X-Custom: value',
        ]];
        yield 'session that is not serialized' => [[
            'session' => [],
        ]];
        yield 'end of the script that is not a boolean' => [[
            'complete' => 1,
        ]];
        yield 'missing value' => [[
            'complete' => null,
        ]];
    }

    // Test custom PHP executable

    public function testConstructorWithCustomPhpExecutable(): void
    {
        $customPhp = PHP_BINARY; // Use the current PHP binary
        $client = new Client($this->testDocumentRoot, 'index.php', null, $customPhp);

        $reflection = new ReflectionClass($client);
        $method = $reflection->getMethod('getPhpExecutable');

        $result = $method->invoke($client);
        $this->assertEquals($customPhp, $result);
    }
}
