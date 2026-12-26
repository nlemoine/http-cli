<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Response\Response;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Static files through the client: a file that can be served is answered without starting PHP, and everything else
 * reaches the front controller as it does without static files.
 */
final class ClientStaticFilesTest extends AbstractHttpCliTestCase
{
    private const string CSS = "body { color: red; }\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestFile('index', '<?php header("X-Front-Controller: yes"); echo "front controller ", $_SERVER["REQUEST_METHOD"], " ", $_SERVER["REQUEST_URI"];');
        $this->createDirectory('assets');
        file_put_contents($this->testDocumentRoot . '/assets/app.css', self::CSS);
    }

    public function testStaticFilesAreNotServedByDefault(): void
    {
        $response = (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/assets/app.css');

        $this->assertFrontController('GET /assets/app.css', $response);
    }

    public function testStaticFileIsServedWithoutStartingPhp(): void
    {
        touch($this->testDocumentRoot . '/assets/app.css', 1_700_000_000);
        // This server would throw when it looks for PHP
        $client = new Client($this->testDocumentRoot, staticFiles: new StaticFiles(), server: new BuiltInServer($this->tempDir . '/missing-php'));

        $response = $client->request('GET', 'http://localhost/assets/app.css');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::CSS, $response->getContent());
        $this->assertSame(
            [
                'Content-Type: text/css; charset=UTF-8',
                'Content-Length: ' . strlen(self::CSS),
                'Last-Modified: Tue, 14 Nov 2023 22:13:20 GMT',
            ],
            $response->getHeaders()
        );
        $this->assertSame([], $response->getSession());
    }

    public function testBinaryFileIsServedUnchanged(): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        file_put_contents($this->testDocumentRoot . '/assets/logo.png', $bytes);

        $response = $this->client()->request('GET', 'http://localhost/assets/logo.png');

        $this->assertSame($bytes, $response->getContent());
        $this->assertContains('Content-Type: image/png', $response->getHeaders());
        $this->assertContains('Content-Length: 256', $response->getHeaders());
    }

    public function testEmptyFileIsServed(): void
    {
        file_put_contents($this->testDocumentRoot . '/assets/empty.js', '');

        $response = $this->client()->request('GET', 'http://localhost/assets/empty.js');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertContains('Content-Length: 0', $response->getHeaders());
    }

    #[DataProvider('headMethodProvider')]
    public function testHeadRequestGetsTheHeadersWithoutTheBody(string $method): void
    {
        $response = $this->client()->request($method, 'http://localhost/assets/app.css');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertContains('Content-Type: text/css; charset=UTF-8', $response->getHeaders());
        $this->assertContains('Content-Length: ' . strlen(self::CSS), $response->getHeaders());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function headMethodProvider(): iterable
    {
        yield 'uppercase' => ['HEAD'];
        yield 'lowercase' => ['head'];
    }

    public function testMethodCaseIsIgnored(): void
    {
        $response = $this->client()->request('get', 'http://localhost/assets/app.css');

        $this->assertSame(self::CSS, $response->getContent());
    }

    #[DataProvider('otherMethodsProvider')]
    public function testOtherMethodsReachTheFrontController(string $method): void
    {
        $response = $this->client()->request($method, 'http://localhost/assets/app.css');

        $this->assertFrontController($method . ' /assets/app.css', $response);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherMethodsProvider(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'DELETE' => ['DELETE'];
        yield 'OPTIONS' => ['OPTIONS'];
    }

    public function testQueryStringIsNotPartOfTheFileName(): void
    {
        $response = $this->client()->request('GET', 'http://localhost/assets/app.css?v=1.2.0');

        $this->assertSame(self::CSS, $response->getContent());
    }

    public function testUrlWithoutSchemeAndHostIsServed(): void
    {
        $response = $this->client()->request('GET', '/assets/app.css');

        $this->assertSame(self::CSS, $response->getContent());
    }

    public function testPhpScriptIsStillExecuted(): void
    {
        $this->createTestFile('script', '<?php echo "executed";');

        $response = $this->client()->request('GET', 'http://localhost/script.php');

        $this->assertSame('executed', $response->getContent());
    }

    #[DataProvider('pathsForTheFrontControllerProvider')]
    public function testEverythingElseReachesTheFrontController(string $path): void
    {
        // Sibling of the document root, which is "<tempDir>/public"
        file_put_contents($this->tempDir . '/outside.css', 'SECRET');
        file_put_contents($this->testDocumentRoot . '/.env', 'SECRET');
        file_put_contents($this->testDocumentRoot . '/config.php.bak', '<?php // SECRET');
        // On a case-insensitive filesystem, "/secret.PHP" reaches this file
        $this->createTestFile('secret', '<?php // SECRET');
        symlink($this->tempDir . '/outside.css', $this->testDocumentRoot . '/assets/link.css');

        $response = $this->client()->request('GET', 'http://localhost' . $path);

        $this->assertFrontController('GET ' . $path, $response);
        $this->assertStringNotContainsString('SECRET', $response->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsForTheFrontControllerProvider(): iterable
    {
        yield 'root' => ['/'];
        yield 'route' => ['/blog/hello-world'];
        yield 'missing file' => ['/assets/missing.css'];
        yield 'directory' => ['/assets'];
        yield 'directory with a trailing separator' => ['/assets/'];
        yield 'hidden file' => ['/.env'];
        yield 'backup of a PHP script' => ['/config.php.bak'];
        yield 'PHP script with an uppercase extension' => ['/secret.PHP'];
        yield 'symlink leaving the document root' => ['/assets/link.css'];
    }

    public function testFileAboveTheDocumentRootReturns404(): void
    {
        file_put_contents($this->tempDir . '/outside.css', 'SECRET');

        $response = $this->client()->request('GET', 'http://localhost/assets/%2e%2e/%2e%2e/outside.css');

        $this->assertSame([404, "File not found.\n"], [$response->getStatusCode(), $response->getContent()]);
    }

    public function testSymlinkLeadingToAnAllowedRootIsServed(): void
    {
        mkdir($this->tempDir . '/vendor/acme/public', 0755, true);
        file_put_contents($this->tempDir . '/vendor/acme/public/widget.js', 'widget();');
        symlink($this->tempDir . '/vendor/acme/public', $this->testDocumentRoot . '/bundles');

        $client = new Client($this->testDocumentRoot, staticFiles: new StaticFiles(allowedRoots: [$this->tempDir]));

        $response = $client->request('GET', 'http://localhost/bundles/widget.js');

        $this->assertSame('widget();', $response->getContent());
        $this->assertContains('Content-Type: text/javascript; charset=UTF-8', $response->getHeaders());
    }

    public function testCustomContentTypesAreUsed(): void
    {
        file_put_contents($this->testDocumentRoot . '/notes.md', '# Notes');

        $client = new Client($this->testDocumentRoot, staticFiles: new StaticFiles(contentTypes: [
            'md' => 'text/markdown; charset=UTF-8',
        ]));

        $response = $client->request('GET', 'http://localhost/notes.md');

        $this->assertSame('# Notes', $response->getContent());
        $this->assertContains('Content-Type: text/markdown; charset=UTF-8', $response->getHeaders());
        $this->assertFrontController('GET /assets/app.css', $client->request('GET', 'http://localhost/assets/app.css'));
    }

    #[DataProvider('staticMethodsProvider')]
    public function testUnreadableFileReachesTheFrontController(string $method): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('File permissions are not enforced');
        }

        chmod($this->testDocumentRoot . '/assets/app.css', 0000);

        try {
            $response = $this->client()->request($method, 'http://localhost/assets/app.css');
        } finally {
            chmod($this->testDocumentRoot . '/assets/app.css', 0644);
        }

        $this->assertContains('X-Front-Controller: yes', $response->getHeaders());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function staticMethodsProvider(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
    }

    public function testDirectoryReplacedByASymlinkLeavingTheDocumentRootIsNotServed(): void
    {
        mkdir($this->tempDir . '/private');
        file_put_contents($this->tempDir . '/private/app.css', 'SECRET');

        $client = $this->client();

        // The path is resolved a first time, while "assets" is a directory
        $this->assertSame(self::CSS, $client->request('GET', 'http://localhost/assets/app.css')->getContent());

        $this->replaceWithSymlinkInAnotherProcess($this->testDocumentRoot . '/assets', $this->tempDir . '/private');

        $response = $client->request('GET', 'http://localhost/assets/app.css');

        $this->assertFrontController('GET /assets/app.css', $response);
    }

    public function testScriptReachedThroughADirectoryReplacedByASymlinkIsNotExecutedAfterAStaticFile(): void
    {
        $this->createDirectory('admin');
        file_put_contents($this->testDocumentRoot . '/admin/run.php', '<?php echo "inside";');
        file_put_contents($this->testDocumentRoot . '/admin/app.css', self::CSS);
        mkdir($this->tempDir . '/private');
        file_put_contents($this->tempDir . '/private/run.php', '<?php echo "outside";');

        // Static files are looked up from the resolved document root, scripts from the one given: with the same
        // spelling for both, what the static request leaves in the realpath cache is what the script request finds
        $client = new Client((string) realpath($this->testDocumentRoot), staticFiles: new StaticFiles());

        $this->assertSame('inside', $client->request('GET', 'http://localhost/admin/run.php')->getContent());
        // No process, so no temporary file to remove: nothing empties the realpath cache on the way
        $this->assertSame(self::CSS, $client->request('GET', 'http://localhost/admin/app.css')->getContent());

        $this->replaceWithSymlinkInAnotherProcess($this->testDocumentRoot . '/admin', $this->tempDir . '/private');

        $response = $client->request('GET', 'http://localhost/admin/run.php');

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testReleaseLinkPointedElsewhereIsFollowedAtTheNextRequest(): void
    {
        foreach (['1', '2'] as $release) {
            mkdir($this->tempDir . '/releases/' . $release . '/public', 0755, true);
            file_put_contents($this->tempDir . '/releases/' . $release . '/public/app.css', 'release ' . $release);
        }
        symlink($this->tempDir . '/releases/1', $this->tempDir . '/current');

        $client = new Client($this->tempDir . '/current/public', frontController: null, staticFiles: new StaticFiles());

        $this->assertSame('release 1', $client->request('GET', 'http://localhost/app.css')->getContent());

        $this->replaceWithSymlinkInAnotherProcess($this->tempDir . '/current', $this->tempDir . '/releases/2');

        $this->assertSame('release 2', $client->request('GET', 'http://localhost/app.css')->getContent());
    }

    public function testInvalidAllowedRootThrowsForARequestThatCouldBeForAStaticFile(): void
    {
        $client = new Client($this->testDocumentRoot, staticFiles: new StaticFiles(allowedRoots: [$this->tempDir . '/missing']));

        // Static files are not looked up for these
        $this->assertFrontController('POST /blog/post', $client->request('POST', 'http://localhost/blog/post'));
        $this->assertSame(200, $client->request('GET', 'http://localhost/index.php')->getStatusCode());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist or is not a directory.');

        $client->request('GET', 'http://localhost/blog/post');
    }

    public function testStaticFileIsServedWithoutAFrontController(): void
    {
        $client = new Client($this->testDocumentRoot, frontController: null, staticFiles: new StaticFiles());

        $response = $client->request('GET', 'http://localhost/assets/app.css');

        $this->assertSame(self::CSS, $response->getContent());
    }

    public function testMissingStaticFileWithoutAFrontControllerReturns404(): void
    {
        $client = new Client($this->testDocumentRoot, frontController: null, staticFiles: new StaticFiles());

        $this->assertSame(404, $client->request('GET', 'http://localhost/assets/missing.css')->getStatusCode());
    }

    public function testADirectoryGivesItsIndexWithoutStartingPhp(): void
    {
        $this->createDirectory('docs');
        file_put_contents($this->testDocumentRoot . '/docs/index.html', '<h1>Docs</h1>');
        $client = new Client($this->testDocumentRoot, staticFiles: new StaticFiles(), server: new BuiltInServer($this->tempDir . '/missing-php'));

        $response = $client->request('GET', 'http://localhost/docs/?a=b');

        $this->assertSame([200, '<h1>Docs</h1>'], [$response->getStatusCode(), $response->getContent()]);
        $this->assertContains('Content-Type: text/html; charset=UTF-8', $response->getHeaders());
    }

    public function testTheIndexOfADirectoryIsOnlyForStaticFiles(): void
    {
        $this->createDirectory('docs');
        file_put_contents($this->testDocumentRoot . '/docs/index.html', 'html');

        $this->assertFrontController('GET /docs/', (new Client($this->testDocumentRoot))->request('GET', 'http://localhost/docs/'));
        $this->assertFrontController('POST /docs/', $this->client()->request('POST', 'http://localhost/docs/'));
    }

    public function testTheHtmlFileOfTheDocumentRootIsOnlyServedWithoutAFrontController(): void
    {
        file_put_contents($this->testDocumentRoot . '/index.html', 'html');

        $this->assertFrontController('GET /', $this->client()->request('GET', 'http://localhost/'));

        $client = new Client($this->testDocumentRoot, frontController: null, staticFiles: new StaticFiles());
        $this->assertFrontController('GET /', $client->request('GET', 'http://localhost/'));

        unlink($this->testDocumentRoot . '/index.php');
        $this->assertSame('html', $client->request('GET', 'http://localhost/')->getContent());
    }

    public function testNonExistentDocumentRootThrows(): void
    {
        $client = new Client($this->tempDir . '/missing-root', staticFiles: new StaticFiles());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('The document root "%s/missing-root" does not exist or is not a directory.', $this->tempDir));

        $client->request('GET', 'http://localhost/assets/app.css');
    }

    public function testDocumentRootGivenAsASymlinkIsResolved(): void
    {
        symlink($this->testDocumentRoot, $this->tempDir . '/current');

        $client = new Client($this->tempDir . '/current', staticFiles: new StaticFiles());

        $response = $client->request('GET', 'http://localhost/assets/app.css');

        $this->assertSame(self::CSS, $response->getContent());
    }

    private function client(): Client
    {
        return new Client($this->testDocumentRoot, staticFiles: new StaticFiles());
    }

    private function assertFrontController(string $expectedRequest, Response $response): void
    {
        $this->assertSame('front controller ' . $expectedRequest, $response->getContent());
    }
}
