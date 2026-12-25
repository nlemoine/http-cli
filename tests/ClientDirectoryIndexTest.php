<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Response\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A request for a directory that has an "index.php" runs this file, as a web server does, and not the front controller.
 */
final class ClientDirectoryIndexTest extends AbstractHttpCliTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Not named "index.php", to tell the front controller from the index of the document root
        $this->createTestFile('front', '<?php echo "front controller";');
        $this->createTestFile('index', '<?php echo "index of the document root";');

        $this->createDirectory('admin');
        $this->createTestFile('admin/index', '<?php echo "admin ", $_SERVER["SCRIPT_NAME"];');
    }

    public function testDirectoryRunsItsIndexWithTheServerVariablesOfThisScript(): void
    {
        $this->createTestFile('admin/index', <<<'PHP'
            <?php
            foreach (["SCRIPT_NAME", "PHP_SELF", "SCRIPT_FILENAME", "REQUEST_URI", "QUERY_STRING", "PATH_INFO"] as $name) {
                echo $name, "=", $_SERVER[$name] ?? "none", "\n";
            }
            PHP);

        $response = $this->client()->request('GET', 'http://localhost/admin/?a=b');

        $expected = <<<TXT
            SCRIPT_NAME=/admin/index.php
            PHP_SELF=/admin/index.php
            SCRIPT_FILENAME={$this->testDocumentRoot}/admin/index.php
            REQUEST_URI=/admin/?a=b
            QUERY_STRING=a=b
            PATH_INFO=none

            TXT;

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($expected, $response->getContent());
    }

    public function testDirectoryRunsItsIndexForAPostRequest(): void
    {
        $this->createTestFile('admin/index', '<?php echo $_SERVER["REQUEST_METHOD"], " ", $_POST["name"];');

        $response = $this->client()->request('POST', '/admin/', RequestOptions::create()->formParams([
            'name' => 'John',
        ])->build());

        $this->assertSame('POST John', $response->getContent());
    }

    #[DataProvider('pathsOfTheDirectoryProvider')]
    public function testPathIsNormalizedLikeTheOneOfAScript(string $path): void
    {
        $response = $this->client()->request('GET', 'http://localhost' . $path);

        $this->assertSame('admin /admin/index.php', $response->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsOfTheDirectoryProvider(): iterable
    {
        yield 'dot segments' => ['/missing/.././admin/'];
        yield 'repeated separators' => ['//admin//'];
        yield 'percent-encoded directory' => ['/%61dmin/'];
        yield 'percent-encoded separator' => ['/admin%2F'];
    }

    public function testDirectoryNamedLikeAScriptRunsItsIndex(): void
    {
        $this->createDirectory('folder.php');
        $this->createTestFile('folder.php/index', '<?php echo $_SERVER["SCRIPT_NAME"];');

        $response = $this->client()->request('GET', 'http://localhost/folder.php/');

        $this->assertSame('/folder.php/index.php', $response->getContent());
    }

    public function testSymlinkToADirectoryOfTheDocumentRootRunsItsIndex(): void
    {
        symlink($this->testDocumentRoot . '/admin', $this->testDocumentRoot . '/link');

        $response = $this->client()->request('GET', 'http://localhost/link/');

        $this->assertSame('admin /link/index.php', $response->getContent());
    }

    public function testSymlinkToTheDocumentRootRunsItsIndex(): void
    {
        symlink($this->testDocumentRoot, $this->testDocumentRoot . '/self');

        $response = $this->client()->request('GET', 'http://localhost/self/');

        $this->assertSame('index of the document root', $response->getContent());
    }

    #[DataProvider('pathsForTheFrontControllerProvider')]
    public function testEverythingElseReachesTheFrontController(string $path): void
    {
        $this->createDirectory('broken-link');
        symlink($this->tempDir . '/missing.php', $this->testDocumentRoot . '/broken-link/index.php');

        $this->createDirectory('empty');
        $this->createDirectory('folder/index.php');

        // What "/admin" followed by "index.php" gives
        $this->createTestFile('adminindex', '<?php echo "adminindex";');

        $response = $this->client()->request('GET', 'http://localhost' . $path);

        $this->assertFrontController($response);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsForTheFrontControllerProvider(): iterable
    {
        yield 'no path' => [''];
        yield 'document root' => ['/'];
        yield 'document root with repeated separators' => ['//'];
        yield 'document root after dot segments' => ['/admin/../'];
        yield 'directory without the trailing separator' => ['/admin'];
        yield 'directory without an index' => ['/empty/'];
        yield 'missing directory' => ['/missing/'];
        yield 'index that is a directory' => ['/folder/'];
        yield 'index that is a broken symlink' => ['/broken-link/'];
    }

    #[DataProvider('pathsLeavingTheDocumentRootProvider')]
    public function testDirectoryOutsideTheDocumentRootReturns404(string $path): void
    {
        // Sibling of the document root, which is "<tempDir>/public"
        mkdir($this->tempDir . '/private');
        file_put_contents($this->tempDir . '/private/index.php', '<?php echo "outside";');
        symlink($this->tempDir . '/private', $this->testDocumentRoot . '/directory-link');

        $this->createDirectory('file-link');
        symlink($this->tempDir . '/private/index.php', $this->testDocumentRoot . '/file-link/index.php');

        $response = $this->client()->request('GET', 'http://localhost' . $path);

        $this->assertSame([404, "File not found.\n"], [$response->getStatusCode(), $response->getContent()]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsLeavingTheDocumentRootProvider(): iterable
    {
        yield 'index that is a symlink' => ['/file-link/'];
        yield 'symlink' => ['/directory-link/'];
        yield 'parent segment' => ['/../private/'];
        yield 'percent-encoded parent segment' => ['/%2e%2e/private/'];
    }

    public function testDirectoryReplacedByASymlinkLeavingTheDocumentRootIsNotExecuted(): void
    {
        mkdir($this->tempDir . '/private');
        file_put_contents($this->tempDir . '/private/index.php', '<?php echo "outside";');

        $client = $this->client();

        // "admin" is resolved a first time, while it is a directory. A 404 leaves it in the realpath cache of PHP.
        $this->assertSame(404, $client->request('GET', 'http://localhost/admin/missing.php')->getStatusCode());

        $this->replaceWithSymlinkInAnotherProcess($this->testDocumentRoot . '/admin', $this->tempDir . '/private');

        $this->assertSame(404, $client->request('GET', 'http://localhost/admin/')->getStatusCode());
    }

    public function testDirectoryRunsItsIndexWithoutAFrontController(): void
    {
        $response = (new Client($this->testDocumentRoot, frontController: null))->request('GET', 'http://localhost/admin/');

        $this->assertSame('admin /admin/index.php', $response->getContent());
    }

    public function testDirectoryWithoutAnIndexReturns404WithoutAFrontController(): void
    {
        $this->createDirectory('empty');

        $response = (new Client($this->testDocumentRoot, frontController: null))->request('GET', 'http://localhost/empty/');

        $this->assertSame([404, "File not found.\n"], [$response->getStatusCode(), $response->getContent()]);
    }

    public function testDocumentRootRunsItsIndexWithoutAFrontController(): void
    {
        $response = (new Client($this->testDocumentRoot, frontController: null))->request('GET', 'http://localhost/');

        $this->assertSame('index of the document root', $response->getContent());
    }

    public function testStaticFilesDoNotChangeTheIndexOfADirectory(): void
    {
        $this->createDirectory('docs');
        file_put_contents($this->testDocumentRoot . '/admin/index.html', 'static');
        file_put_contents($this->testDocumentRoot . '/docs/index.html', 'static');

        $client = new Client($this->testDocumentRoot, 'front.php', staticFiles: new StaticFiles());

        $this->assertSame('admin /admin/index.php', $client->request('GET', 'http://localhost/admin/')->getContent());
        $this->assertFrontController($client->request('GET', 'http://localhost/docs/'));
    }

    private function client(): Client
    {
        return new Client($this->testDocumentRoot, 'front.php');
    }

    private function assertFrontController(Response $response): void
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('front controller', $response->getContent());
    }
}
