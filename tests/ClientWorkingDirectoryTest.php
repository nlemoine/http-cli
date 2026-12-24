<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Under a web server, a script runs in its own directory. The expected values are those of "php -S" and php-cgi.
 */
final class ClientWorkingDirectoryTest extends AbstractHttpCliTestCase
{
    private const string PRINT_DIRECTORY = '<?php echo getcwd();';

    private string $callerDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->callerDirectory = (string) getcwd();
        $this->createDirectory('admin');
    }

    protected function tearDown(): void
    {
        chdir($this->callerDirectory);

        parent::tearDown();
    }

    public function testRelativePathsStartFromTheDirectoryOfTheScript(): void
    {
        $this->createTestFile('admin/index', '<?php require "./part.php"; file_put_contents("written.txt", "written");');
        $this->createTestFile('admin/part', '<?php echo "part of admin";');
        $this->createTestFile('part', '<?php echo "part of the document root";');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/admin/index.php');

        $this->assertSame('part of admin', $response->getContent());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertFileExists($this->testDocumentRoot . '/admin/written.txt');
        $this->assertFileDoesNotExist($this->testDocumentRoot . '/written.txt');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urlProvider(): iterable
    {
        yield 'front controller' => ['/some/route', ''];
        yield 'script of the document root' => ['/index.php', ''];
        yield 'script of a directory' => ['/admin/index.php', '/admin'];
        yield 'index of a directory' => ['/admin/', '/admin'];
    }

    #[DataProvider('urlProvider')]
    public function testWorkingDirectoryIsTheOneOfTheScript(string $url, string $expectedDirectory): void
    {
        $this->createTestFile('index', self::PRINT_DIRECTORY);
        $this->createTestFile('admin/index', self::PRINT_DIRECTORY);

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost' . $url);

        $this->assertSame(realpath($this->testDocumentRoot . $expectedDirectory), $response->getContent());
    }

    public function testFrontControllerGivenAsAnAbsolutePath(): void
    {
        $file = $this->createTestFile('admin/front', self::PRINT_DIRECTORY);

        $response = (new Client($this->testDocumentRoot, $file))->request('GET', 'http://localhost/');

        $this->assertSame(realpath($this->testDocumentRoot . '/admin'), $response->getContent());
    }

    public function testLinkedScriptRunsInTheDirectoryOfTheLink(): void
    {
        $this->createDirectory('shared');
        $target = $this->createTestFile('shared/target', self::PRINT_DIRECTORY);
        symlink($target, $this->testDocumentRoot . '/admin/link.php');

        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/admin/link.php');

        $this->assertSame(realpath($this->testDocumentRoot . '/admin'), $response->getContent());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function relativeDocumentRootProvider(): iterable
    {
        yield 'current directory' => ['public', '.'];
        yield 'directory of the current one' => ['', 'public'];
        yield 'with a leading dot' => ['', './public/'];
        yield 'parent of the current directory' => ['public/admin', '..'];
    }

    #[DataProvider('relativeDocumentRootProvider')]
    public function testRelativeDocumentRoot(string $currentDirectory, string $documentRoot): void
    {
        $this->createTestFile('admin/index', '<?php echo getcwd(), "\n", $_SERVER["DOCUMENT_ROOT"], "\n", $_SERVER["SCRIPT_FILENAME"];');
        chdir($this->tempDir . '/' . $currentDirectory);

        $response = (new Client($documentRoot))->request('GET', 'http://localhost/admin/index.php');

        $expectedRoot = realpath($this->testDocumentRoot);
        $expectedDirectory = realpath($this->testDocumentRoot . '/admin');
        $this->assertSame("{$expectedDirectory}\n{$expectedRoot}\n{$expectedRoot}/admin/index.php", $response->getContent());
    }

    public function testTheRootOfTheSystemIsNotTheCurrentDirectory(): void
    {
        $this->createTestFile('index', self::PRINT_DIRECTORY);
        chdir($this->testDocumentRoot);

        $this->assertSame(404, (new Client('/'))->request('GET', 'http://localhost/index.php')->getStatusCode());
    }

    public function testRelativePathToPhpStartsFromTheDocumentRoot(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('The PHP binary is a shell script');
        }

        $this->createTestFile('admin/index', self::PRINT_DIRECTORY);
        file_put_contents($this->testDocumentRoot . '/php', sprintf("#!/bin/sh\nexec %s \"\$@\"\n", escapeshellarg(PHP_BINARY)));
        chmod($this->testDocumentRoot . '/php', 0755);

        $response = (new Client($this->testDocumentRoot, server: new BuiltInServer('./php')))->request('GET', 'http://localhost/admin/index.php');

        $this->assertSame(realpath($this->testDocumentRoot . '/admin'), $response->getContent());
    }

    public function testWorkingDirectoryOfTheCallerDoesNotChange(): void
    {
        $this->createTestFile('admin/index', self::PRINT_DIRECTORY);

        (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/admin/index.php', RequestOptions::empty());

        $this->assertSame($this->callerDirectory, getcwd());
    }
}
