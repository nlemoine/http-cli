<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\DocumentRoot;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\DocumentRoot\ScriptResolver;
use n5s\HttpCli\Exception\ScriptNotFoundException;
use n5s\HttpCli\Exception\ScriptNotReadableException;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The script a request runs must be a file inside the document root.
 */
final class ScriptResolverTest extends AbstractHttpCliTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Outside of the document root, which is "<tempDir>/public"
        mkdir($this->tempDir . '/private');
        mkdir($this->tempDir . '/public-other');

        foreach (['outside.php', 'private/index.php', 'private/run.php', 'public-other/run.php'] as $file) {
            touch($this->tempDir . '/' . $file);
        }

        foreach (['sub/deep', 'empty', 'folder.php/sub', 'api.php', 'odd/index.php'] as $directory) {
            $this->createDirectory($directory);
        }

        foreach (['index', 'probe', '-v', '.hidden', 'a b+c', 'sub/index', 'sub/page', 'api.php/index', 'odd/index.php/run'] as $name) {
            $this->createTestFile($name, '');
        }

        touch($this->testDocumentRoot . '/SECRET.PHP');
        touch($this->testDocumentRoot . '/probe.php5');
    }

    #[DataProvider('scriptsProvider')]
    public function testPathThatNamesAScript(string $path, string $scriptName, string $pathInfo = ''): void
    {
        $this->assertScript($scriptName, $pathInfo, $this->resolver()->resolvePath($path));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function scriptsProvider(): iterable
    {
        yield 'script' => ['/probe.php', '/probe.php'];
        yield 'in a directory' => ['/sub/page.php', '/sub/page.php'];
        yield 'starting with a dash' => ['/-v.php', '/-v.php'];
        yield 'hidden' => ['/.hidden.php', '/.hidden.php'];
        yield 'repeated slashes' => ['//sub///page.php', '/sub/page.php'];
        yield 'dot segments' => ['/sub/./../sub/./page.php', '/sub/page.php'];
        yield 'encoded letter' => ['/pro%62e.php', '/probe.php'];
        yield 'encoded extension' => ['/probe%2Ephp', '/probe.php'];
        yield 'encoded dot segments' => ['/sub/%2E%2E/probe.php', '/probe.php'];
        yield 'encoded slash' => ['/sub%2fpage.php', '/sub/page.php'];
        yield 'encoded space, and a plus sign that is not one' => ['/a%20b+c.php', '/a b+c.php'];
        yield 'directory named like a script' => ['/api.php/index.php', '/api.php/index.php'];
        yield 'path info' => ['/probe.php/extra/path', '/probe.php', '/extra/path'];
        yield 'path info is decoded once' => ['/probe.php/%C3%A9%20%2541', '/probe.php', '/é %41'];
        yield 'path info that is only a slash' => ['/probe.php/', '/probe.php', '/'];
        yield 'path info that ends with a slash' => ['/probe.php/a/', '/probe.php', '/a/'];
        yield 'path info that ends with a dot' => ['/probe.php/a/.', '/probe.php', '/a/'];
        yield 'path info that ends with two dots' => ['/probe.php/a/..', '/probe.php', '/'];
        yield 'path info with a name that ends with a dot' => ['/probe.php/a.', '/probe.php', '/a.'];
        yield 'path info is normalized' => ['/probe.php//a//../b', '/probe.php', '/b'];
        yield 'path info after a directory named like a script' => ['/api.php/index.php/x', '/api.php/index.php', '/x'];
        yield 'the first script is the one that runs' => ['/probe.php/index.php', '/probe.php', '/index.php'];
        yield 'dot segments that leave the script' => ['/missing.php/../probe.php', '/probe.php'];
        yield 'script in a directory named index.php' => ['/odd/index.php/run.php', '/odd/index.php/run.php'];
        yield 'index of a directory' => ['/sub/', '/sub/index.php'];
        yield 'index of a directory, repeated slashes' => ['//sub//', '/sub/index.php'];
        yield 'index of a directory, dot at the end' => ['/sub/.', '/sub/index.php'];
        yield 'index of a directory, two dots at the end' => ['/sub/deep/..', '/sub/index.php'];
        yield 'index of a directory, encoded' => ['/s%75b%2F', '/sub/index.php'];
        yield 'index of a directory named like a script' => ['/api.php/', '/api.php/index.php'];
    }

    #[DataProvider('otherPathsProvider')]
    public function testPathThatNamesNoScript(string $path): void
    {
        $this->assertNull($this->resolver()->resolvePath($path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherPathsProvider(): iterable
    {
        yield 'root, although it has an index.php' => ['/'];
        yield 'root with dot segments' => ['/sub/..'];
        yield 'pretty URL' => ['/some/pretty/url'];
        yield 'pretty URL that ends with a slash' => ['/some/pretty/url/'];
        yield 'other extension' => ['/feed.xml'];
        yield 'extension that starts as php' => ['/probe.php5'];
        yield 'extension in uppercase' => ['/SECRET.PHP'];
        yield 'name without an extension' => ['/probe'];
        yield 'space after the extension' => ['/probe.php%20'];
        yield 'encoded twice' => ['/probe%252Ephp'];
        yield 'directory with an index, without the slash' => ['/sub'];
        yield 'directory without an index' => ['/empty/'];
        yield 'directory whose index.php is a directory' => ['/odd/'];
        yield 'directory named like a script, with a slash' => ['/folder.php/'];
        yield 'in a directory named like a script' => ['/folder.php/sub'];
    }

    #[DataProvider('pathsNotFoundProvider')]
    public function testPathNotFound(string $path): void
    {
        $this->expectException(ScriptNotFoundException::class);

        $this->resolver()->resolvePath($path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsNotFoundProvider(): iterable
    {
        yield 'missing script' => ['/missing.php'];
        yield 'missing script starting with a dash' => ['/-h.php'];
        yield 'missing script with a path info' => ['/missing.php/extra'];
        yield 'missing script with a slash' => ['/missing.php/'];
        yield 'missing script before one that exists' => ['/missing.php/probe.php'];
        yield 'missing script in a directory named like a script' => ['/api.php/missing.php'];
        yield 'directory named like a script' => ['/folder.php'];
        yield 'script used as a directory' => ['/probe.php5/x.php'];
        yield 'NUL' => ['/probe%00.php'];
        yield 'NUL after the extension' => ['/probe.php%00'];
        yield 'NUL that is not encoded' => ["/probe\0.php"];
        yield 'NUL in the path info' => ['/probe.php/%00'];
        yield 'NUL without a script' => ['/a%00'];
        yield 'NUL in a directory' => ['/sub%00/'];
        yield 'parent segment' => ['/../outside.php'];
        yield 'parent segment after a directory' => ['/sub/../../outside.php'];
        yield 'parent segment after a dot' => ['/./../outside.php'];
        yield 'parent segment in the path info' => ['/probe.php/../../outside.php'];
        yield 'encoded parent segment' => ['/%2e%2e/outside.php'];
        yield 'half encoded parent segment' => ['/.%2E/outside.php'];
        yield 'encoded slash after a parent segment' => ['/..%2Foutside.php'];
        yield 'encoded slash before a parent segment' => ['/sub%2F..%2F..%2Foutside.php'];
        yield 'above the document root and back' => ['/../public/probe.php'];
        yield 'above the document root without a script' => ['/../a'];
        yield 'directory above the document root' => ['/../private/'];
        yield 'directory next to the document root that starts with the same name' => ['/../public-other/run.php'];
    }

    public function testABackslashIsNotASeparatorOnPosix(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->expectException(ScriptNotFoundException::class);
            $this->resolver()->resolvePath('/..\outside.php');

            return;
        }

        // A file name as any other, that a web server on the same system would look for
        touch($this->testDocumentRoot . '/..\outside.php');

        $this->assertScript('/..\outside.php', '', $this->resolver()->resolvePath('/..%5Coutside.php'));
    }

    #[DataProvider('symlinksLeavingTheDocumentRootProvider')]
    public function testASymlinkCannotLeaveTheDocumentRoot(string $target, string $link, string $path): void
    {
        symlink($this->tempDir . '/' . $target, $this->testDocumentRoot . '/' . $link);

        $this->expectException(ScriptNotFoundException::class);

        $this->resolver()->resolvePath($path);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function symlinksLeavingTheDocumentRootProvider(): iterable
    {
        yield 'script' => ['outside.php', 'link.php', '/link.php'];
        yield 'script with a path info' => ['outside.php', 'link.php', '/link.php/extra'];
        yield 'directory' => ['private', 'link', '/link/run.php'];
        yield 'directory named like a script' => ['private', 'link.php', '/link.php/run.php'];
        yield 'directory next to the document root that starts with the same name' => ['public-other', 'link', '/link/run.php'];
        yield 'index' => ['outside.php', 'empty/index.php', '/empty/'];
        yield 'directory with an index' => ['private', 'link', '/link/'];
        yield 'directory named like a script with an index' => ['private', 'link.php', '/link.php/'];
        yield 'parent directory' => ['.', 'link', '/link/private/'];
    }

    public function testASymlinkMayStayInsideTheDocumentRoot(): void
    {
        symlink($this->testDocumentRoot . '/probe.php', $this->testDocumentRoot . '/alias.php');
        symlink($this->testDocumentRoot . '/sub', $this->testDocumentRoot . '/alias');

        // The names are the ones of the request, as with a web server
        $this->assertScript('/alias.php', '', $this->resolver()->resolvePath('/alias.php'), 'probe.php');
        $this->assertScript('/alias/page.php', '', $this->resolver()->resolvePath('/alias/page.php'), 'sub/page.php');
        $this->assertScript('/alias/index.php', '', $this->resolver()->resolvePath('/alias/'), 'sub/index.php');
    }

    public function testABrokenSymlinkIsAMissingFile(): void
    {
        symlink($this->testDocumentRoot . '/missing', $this->testDocumentRoot . '/broken.php');
        symlink($this->testDocumentRoot . '/missing', $this->testDocumentRoot . '/empty/index.php');

        $this->assertNull($this->resolver()->resolvePath('/empty/'));

        $this->expectException(ScriptNotFoundException::class);

        $this->resolver()->resolvePath('/broken.php');
    }

    public function testTheDocumentRootMayBeASymlink(): void
    {
        symlink($this->testDocumentRoot, $this->tempDir . '/current');
        $resolver = new ScriptResolver($this->tempDir . '/current/', $this->tempDir . '/current/probe.php');

        $this->assertScript('/sub/page.php', '', $resolver->resolvePath('/sub/page.php'));
        $this->assertScript('/probe.php', '', $resolver->resolveFrontController());

        // Absolute path written with the target of the link
        $resolver = new ScriptResolver($this->tempDir . '/current', realpath($this->testDocumentRoot) . '/probe.php');
        $this->assertScript('/probe.php', '', $resolver->resolveFrontController());
    }

    #[DataProvider('pathsBehindALinkProvider')]
    public function testADirectoryReplacedByASymlinkIsSeen(string $path): void
    {
        $resolver = $this->resolver();
        $this->assertInstanceOf(Script::class, $resolver->resolvePath($path));

        $this->replaceWithSymlinkInAnotherProcess($this->testDocumentRoot . '/sub', $this->tempDir . '/private');
        touch($this->tempDir . '/private/page.php');

        $this->expectException(ScriptNotFoundException::class);

        $resolver->resolvePath($path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsBehindALinkProvider(): iterable
    {
        yield 'script' => ['/sub/page.php'];
        yield 'index' => ['/sub/'];
    }

    #[DataProvider('unreadableScriptsProvider')]
    public function testUnreadableScript(?string $path, string $scriptName): void
    {
        $this->removePermissions($this->testDocumentRoot . $scriptName);
        $resolver = $this->resolver('probe.php');

        $this->expectException(ScriptNotReadableException::class);
        $this->expectExceptionMessage('The script "' . $scriptName . '" is not readable.');

        $path === null ? $resolver->resolveFrontController() : $resolver->resolvePath($path);
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function unreadableScriptsProvider(): iterable
    {
        yield 'script' => ['/probe.php/extra', '/probe.php'];
        yield 'index of a directory' => ['/sub/', '/sub/index.php'];
        yield 'configured file' => [null, '/probe.php'];
    }

    public function testNothingIsSaidOfAnUnreadableFileOutsideOfTheDocumentRoot(): void
    {
        $this->removePermissions($this->tempDir . '/outside.php');
        symlink($this->tempDir . '/outside.php', $this->testDocumentRoot . '/link.php');

        $this->expectException(ScriptNotFoundException::class);
        $this->expectExceptionMessage('The script "/link.php" does not exist in the document root.');

        $this->resolver()->resolvePath('/link.php');
    }

    public function testNamesThatDifferByTheirCaseFollowTheFilesystem(): void
    {
        if (is_file($this->testDocumentRoot . '/PROBE.php')) {
            $this->assertSame(fileinode($this->testDocumentRoot . '/probe.php'), fileinode((string) $this->resolver()->resolvePath('/PROBE.php')?->realPath));
            $this->assertSame(fileinode($this->testDocumentRoot . '/sub/index.php'), fileinode((string) $this->resolver()->resolvePath('/SUB/')?->realPath));

            return;
        }

        $this->assertNull($this->resolver()->resolvePath('/SUB/'));

        $this->expectException(ScriptNotFoundException::class);

        $this->resolver()->resolvePath('/PROBE.php');
    }

    #[DataProvider('frontControllersProvider')]
    public function testFrontController(string $file, string $scriptName): void
    {
        $file = str_replace('{root}', $this->testDocumentRoot, $file);

        $this->assertScript($scriptName, '', $this->resolver($file)->resolveFrontController());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function frontControllersProvider(): iterable
    {
        yield 'name' => ['probe.php', '/probe.php'];
        yield 'relative path' => ['./sub/../sub//page.php', '/sub/page.php'];
        yield 'other extension' => ['SECRET.PHP', '/SECRET.PHP'];
        yield 'absolute path' => ['{root}/sub/page.php', '/sub/page.php'];
        yield 'absolute path that is not normalized' => ['{root}//sub/../probe.php', '/probe.php'];
    }

    #[DataProvider('frontControllersNotFoundProvider')]
    public function testFrontControllerNotFound(string $file): void
    {
        $file = str_replace(['{root}', '{tempDir}'], [$this->testDocumentRoot, $this->tempDir], $file);

        $this->expectException(ScriptNotFoundException::class);

        $this->resolver($file)->resolveFrontController();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frontControllersNotFoundProvider(): iterable
    {
        yield 'missing' => ['missing.php'];
        yield 'empty' => [''];
        yield 'document root' => ['{root}/'];
        yield 'directory' => ['sub'];
        yield 'NUL' => ["probe.php\0"];
        yield 'not decoded, it is not a URL' => ['pro%62e.php'];
        yield 'relative path outside' => ['../outside.php'];
        yield 'absolute path outside' => ['{tempDir}/outside.php'];
        yield 'absolute path of a script outside that also exists inside' => ['/probe.php'];
        yield 'absolute path that leaves the document root' => ['{root}/../outside.php'];
        yield 'directory that starts with the same name' => ['{root}-other/run.php'];
    }

    public function testFrontControllerCannotBeASymlinkLeavingTheDocumentRoot(): void
    {
        symlink($this->tempDir . '/outside.php', $this->testDocumentRoot . '/link.php');

        $this->expectException(ScriptNotFoundException::class);

        $this->resolver('link.php')->resolveFrontController();
    }

    public function testWithoutAFrontController(): void
    {
        $resolver = new ScriptResolver($this->testDocumentRoot, null);

        $this->assertScript('/probe.php', '', $resolver->resolvePath('/probe.php'));
        $this->assertScript('/sub/index.php', '', $resolver->resolvePath('/sub/'));
        $this->assertScript('/index.php', '', $resolver->resolvePath('/'));
        $this->assertNull($resolver->resolvePath('/some/pretty/url'));

        $this->expectException(ScriptNotFoundException::class);

        $resolver->resolveFrontController();
    }

    public function testTheDocumentRootMayBeTheRootOfTheFilesystem(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Each drive has its own root');
        }

        $path = $this->testDocumentRoot . '/probe.php';
        $resolver = new ScriptResolver('/', $path);

        foreach ([$resolver->resolvePath($path), $resolver->resolveFrontController()] as $script) {
            $this->assertSame([realpath($path), $path], [$script?->realPath, $script?->scriptName]);
        }
    }

    public function testAnEmptyDocumentRootIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ScriptResolver('', 'index.php');
    }

    #[DataProvider('invalidDocumentRootsProvider')]
    public function testInvalidDocumentRootThrows(string $name): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not a directory');

        (new ScriptResolver($this->testDocumentRoot . $name, 'index.php'))->resolvePath('/');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDocumentRootsProvider(): iterable
    {
        yield 'missing' => ['/missing'];
        yield 'file' => ['/probe.php'];
    }

    private function resolver(string $file = 'index.php'): ScriptResolver
    {
        return new ScriptResolver($this->testDocumentRoot, $file);
    }

    private function removePermissions(string $file): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('File permissions are not enforced');
        }

        chmod($file, 0000);
    }

    /**
     * @param string|null $file The file that runs, relative to the document root, when a link gives it another name
     */
    private function assertScript(string $scriptName, string $pathInfo, ?Script $script, ?string $file = null): void
    {
        $this->assertNotNull($script);
        $this->assertSame(
            [realpath($this->testDocumentRoot . '/' . ($file ?? $scriptName)), $scriptName, $pathInfo],
            [$script->realPath, $script->scriptName, $script->pathInfo]
        );
    }
}
