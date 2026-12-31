<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\DocumentRoot;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\StaticFiles;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/**
 * Which file a request path gives access to. Everything refused here goes to the front controller, as it does when
 * static files are not enabled.
 */
final class StaticFilesTest extends AbstractHttpCliTestCase
{
    private string $documentRootRealPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documentRootRealPath = (string) realpath($this->testDocumentRoot);

        $this->write($this->testDocumentRoot . '/app.css', 'body{}');
        $this->write($this->testDocumentRoot . '/assets/js/app.js', 'let a;');
    }

    public function testFileOfTheDocumentRootIsResolved(): void
    {
        $this->assertSame(
            [$this->documentRootRealPath . DIRECTORY_SEPARATOR . 'app.css', 'text/css; charset=UTF-8'],
            (new StaticFiles())->resolve($this->documentRootRealPath, '/app.css')
        );
    }

    public function testFileInASubdirectoryIsResolved(): void
    {
        $this->assertSame(
            [
                $this->documentRootRealPath . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, ['assets', 'js', 'app.js']),
                'text/javascript; charset=UTF-8',
            ],
            (new StaticFiles())->resolve($this->documentRootRealPath, '/assets/js/app.js')
        );
    }

    #[DataProvider('equivalentPathsProvider')]
    public function testPathIsNormalizedLikeAWebServerDoes(string $path): void
    {
        $this->assertResolvesTo('assets/js/app.js', new StaticFiles(), $path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function equivalentPathsProvider(): iterable
    {
        yield 'repeated separators' => ['//assets///js/app.js'];
        yield 'dot segment' => ['/assets/./js/app.js'];
        yield 'parent segment inside the document root' => ['/assets/css/../js/app.js'];
        yield 'percent-encoded letter' => ['/assets/js/%61pp.js'];
        yield 'percent-encoded separator' => ['/assets%2Fjs%2Fapp.js'];
        yield 'percent-encoded parent segment inside the document root' => ['/assets/css/%2e%2e/js/app.js'];
    }

    public function testPercentEncodedFileNameIsDecoded(): void
    {
        $this->write($this->testDocumentRoot . '/my file+1.css', '');

        $this->assertResolvesTo('my file+1.css', new StaticFiles(), '/my%20file+1.css');
    }

    public function testPathIsDecodedOnlyOnce(): void
    {
        $this->write($this->testDocumentRoot . '/100%25.css', '');

        // "%2525" is "%25" once decoded, the name of the file
        $this->assertResolvesTo('100%25.css', new StaticFiles(), '/100%2525.css');
        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, '/100%25.css'));
    }

    public function testExtensionCaseIsIgnored(): void
    {
        $this->write($this->testDocumentRoot . '/LOGO.PNG', '');

        $this->assertSame(
            [$this->documentRootRealPath . DIRECTORY_SEPARATOR . 'LOGO.PNG', 'image/png'],
            (new StaticFiles())->resolve($this->documentRootRealPath, '/LOGO.PNG')
        );
    }

    #[DataProvider('namesTheFilesystemMayTreatAsEqualProvider')]
    public function testNameThatIsNotTheOneOnDiskIsRefused(string $file, string $path): void
    {
        // Each path opens the file on some filesystem: one that ignores case, or the characters HFS+ ignores. Where it
        // doesn't, there is simply no such file.
        $this->write($this->testDocumentRoot . '/' . $file, 'secret');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, $path));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function namesTheFilesystemMayTreatAsEqualProvider(): iterable
    {
        yield 'file name in another case' => ['style.css', '/STYLE.CSS'];
        yield 'extension in another case' => ['style.css', '/style.CSS'];
        yield 'directory name in another case' => ['assets/js/app.js', '/Assets/js/app.js'];
        yield 'hidden file behind a zero width non-joiner' => ['.auth.json', '/%E2%80%8C.auth.json'];
        yield 'hidden file behind a byte order mark' => ['.auth.json', '/%EF%BB%BF.auth.json'];
        yield 'hidden directory behind a byte order mark' => ['.vscode/settings.json', '/%EF%BB%BF.vscode/settings.json'];
        yield 'ignored character inside a visible name' => ['style.css', '/style%E2%80%8C.css'];
    }

    #[DataProvider('linkTargetsTheFilesystemMayTreatAsEqualProvider')]
    public function testLinkTargetThatIsNotTheNameOnDiskIsRefused(string $file, string $target, string $link): void
    {
        $this->write($this->tempDir . '/' . $file, 'secret');
        symlink($this->tempDir . '/' . $target, $this->testDocumentRoot . '/' . $link);

        $staticFiles = new StaticFiles([$this->tempDir]);

        $this->assertNull($staticFiles->resolve($this->documentRootRealPath, '/' . $link));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function linkTargetsTheFilesystemMayTreatAsEqualProvider(): iterable
    {
        yield 'hidden file behind a zero width non-joiner' => ['.auth.json', "\u{200C}.auth.json", 'link.json'];
    }

    public function testLinkTargetInAnotherCase(): void
    {
        $this->write($this->tempDir . '/shared/app.css', '');
        symlink($this->tempDir . '/SHARED/app.css', $this->testDocumentRoot . '/link.css');

        $resolved = (new StaticFiles([$this->tempDir]))->resolve($this->documentRootRealPath, '/link.css');

        // Windows gives the name on disk. Elsewhere it is the one of the link, or there is no such file.
        $expected = \DIRECTORY_SEPARATOR === '\\' ? [realpath($this->tempDir . '/shared/app.css'), 'text/css; charset=UTF-8'] : null;
        $this->assertSame($expected, $resolved);
    }

    public function testDirectoryThatCannotBeListedIsRefused(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('Directory permissions are not enforced');
        }

        // The file can still be opened, but its name can't be compared with the one on disk
        chmod($this->testDocumentRoot . '/assets', 0111);

        try {
            $resolved = (new StaticFiles())->resolve($this->documentRootRealPath, '/assets/js/app.js');
        } finally {
            chmod($this->testDocumentRoot . '/assets', 0755);
        }

        $this->assertNull($resolved);
    }

    #[DataProvider('refusedFilesProvider')]
    public function testFileThatExistsButMustNotBeServedIsRefused(string $file, string $path): void
    {
        $this->write($this->testDocumentRoot . '/' . $file, 'secret');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, $path));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFilesProvider(): iterable
    {
        yield 'PHP script' => ['config.php', '/config.php'];
        // On a case-insensitive filesystem, this name also reaches config.php
        yield 'PHP script with an uppercase extension' => ['backup.PHP', '/backup.PHP'];
        yield 'backup of a PHP script' => ['config.php.bak', '/config.php.bak'];
        yield 'PHP script with a percent-encoded dot' => ['config.php', '/config%2Ephp'];
        yield 'extension that is not in the list' => ['notes.md', '/notes.md'];
        yield 'file without extension' => ['Makefile', '/Makefile'];
        yield 'allowed extension that is not the last one' => ['app.css.orig', '/app.css.orig'];
        yield 'hidden file' => ['.env', '/.env'];
        yield 'hidden file with an allowed extension' => ['.secrets.json', '/.secrets.json'];
        yield 'file in a hidden directory' => ['.git/config.json', '/.git/config.json'];
        yield 'file in a nested hidden directory' => ['assets/.cache/app.css', '/assets/.cache/app.css'];
        yield 'file followed by a separator' => ['style.css', '/style.css/'];
        yield 'file followed by a percent-encoded separator' => ['style.css', '/style.css%2F'];
        yield 'file followed by a dot segment' => ['style.css', '/style.css/.'];
        yield 'file followed by a parent segment' => ['style.css', '/style.css/missing/..'];
        yield 'file followed by a null byte' => ['style.css', '/style.css%00'];
        yield 'null byte before an allowed extension' => ['config.php', '/config.php%00.css'];
    }

    public function testWellKnownDirectoryIsNotHidden(): void
    {
        $this->write($this->testDocumentRoot . '/.well-known/security.txt', '');

        $this->assertResolvesTo('.well-known/security.txt', new StaticFiles(), '/.well-known/security.txt');
    }

    public function testNameThatOnlyStartsLikeWellKnownIsHidden(): void
    {
        $this->write($this->testDocumentRoot . '/.well-known-not/security.txt', '');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, '/.well-known-not/security.txt'));
    }

    #[DataProvider('pathsWithoutFileProvider')]
    public function testPathThatIsNotAFileIsRefused(string $path): void
    {
        $this->createDirectory('folder.css');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, $path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsWithoutFileProvider(): iterable
    {
        yield 'empty path' => [''];
        yield 'root' => ['/'];
        yield 'missing file' => ['/missing.css'];
        yield 'directory' => ['/assets'];
        yield 'directory with a trailing separator' => ['/assets/'];
        yield 'directory named like a file' => ['/folder.css'];
    }

    #[TestWith(['/docs/'])]
    #[TestWith(['//docs//'])]
    #[TestWith(['/docs%2F'])]
    #[TestWith(['/docs/.'])]
    #[TestWith(['/docs/guide/..'])]
    public function testADirectoryGivesItsIndex(string $path): void
    {
        $this->write($this->testDocumentRoot . '/docs/index.html', '<h1>Docs</h1>');

        $this->assertResolvesTo('docs/index.html', new StaticFiles(), $path);
    }

    #[DataProvider('refusedIndexesProvider')]
    public function testTheIndexOfADirectoryFollowsTheRulesOfTheFiles(string $file, string $path): void
    {
        $this->write($this->testDocumentRoot . '/' . $file, 'secret');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, $path));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedIndexesProvider(): iterable
    {
        yield 'directory without the trailing separator' => ['docs/index.html', '/docs'];
        yield 'hidden directory' => ['.git/index.html', '/.git/'];
        yield 'name in another case' => ['docs/INDEX.HTML', '/docs/'];
        yield 'another extension' => ['docs/index.htm', '/docs/'];
        yield 'directory with this name' => ['docs/index.html/app.css', '/docs/'];
        yield 'parent directory' => ['docs/index.html', '/docs/missing/'];
    }

    public function testTheIndexOfADirectoryNeedsItsContentType(): void
    {
        $this->write($this->testDocumentRoot . '/docs/index.html', 'secret');

        $this->assertNull((new StaticFiles(contentTypes: [
            'css' => 'text/css',
        ]))->resolve($this->documentRootRealPath, '/docs/'));
    }

    #[TestWith([''])]
    #[TestWith(['/'])]
    #[TestWith(['/assets/..'])]
    public function testTheIndexOfTheDocumentRootIsTheFrontControllerIfThereIsOne(string $path): void
    {
        $this->write($this->testDocumentRoot . '/index.html', '<h1>Home</h1>');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, $path));
        $this->assertSame(
            [$this->documentRootRealPath . DIRECTORY_SEPARATOR . 'index.html', 'text/html; charset=UTF-8'],
            (new StaticFiles())->resolve($this->documentRootRealPath, $path, hasFrontController: false)
        );
    }

    #[DataProvider('pathsEscapingTheDocumentRootProvider')]
    public function testPathEscapingTheDocumentRootIsRefused(string $path): void
    {
        // Sibling of the document root, which is "<tempDir>/public"
        $this->write($this->tempDir . '/outside.css', 'outside');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, $path));
        // An allowed root is where a symbolic link may lead, not a second document root
        $this->assertNull((new StaticFiles([$this->tempDir]))->resolve($this->documentRootRealPath, $path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsEscapingTheDocumentRootProvider(): iterable
    {
        yield 'parent segment' => ['/../outside.css'];
        yield 'parent segment after a subdirectory' => ['/assets/../../outside.css'];
        yield 'dot then parent segment' => ['/./../outside.css'];
        yield 'percent-encoded parent segment' => ['/%2e%2e/outside.css'];
        yield 'percent-encoded parent segment and separator' => ['/%2e%2e%2foutside.css'];
        yield 'percent-encoded separators after a subdirectory' => ['/assets%2f..%2f..%2foutside.css'];
    }

    public function testSymlinkInsideTheDocumentRootIsFollowed(): void
    {
        symlink($this->testDocumentRoot . '/app.css', $this->testDocumentRoot . '/alias.css');

        $this->assertResolvesTo('app.css', new StaticFiles(), '/alias.css');
    }

    public function testContentTypeComesFromTheRequestPath(): void
    {
        symlink($this->testDocumentRoot . '/app.css', $this->testDocumentRoot . '/styles.txt');

        $this->assertSame(
            [$this->documentRootRealPath . DIRECTORY_SEPARATOR . 'app.css', 'text/plain; charset=UTF-8'],
            (new StaticFiles())->resolve($this->documentRootRealPath, '/styles.txt')
        );
    }

    public function testHiddenSymlinkLeadingToAVisibleDirectoryIsRefused(): void
    {
        symlink($this->testDocumentRoot . '/assets', $this->testDocumentRoot . '/.build');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, '/.build/js/app.js'));
    }

    public function testSymlinkLeavingTheDocumentRootIsRefused(): void
    {
        $this->write($this->tempDir . '/outside.css', 'outside');
        symlink($this->tempDir . '/outside.css', $this->testDocumentRoot . '/link.css');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, '/link.css'));
    }

    public function testSymlinkToADirectoryNextToTheDocumentRootIsRefused(): void
    {
        // Starts with the path of the document root, without being inside it
        $this->write($this->tempDir . '/public-private/app.css', 'private');
        symlink($this->tempDir . '/public-private', $this->testDocumentRoot . '/private');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, '/private/app.css'));
    }

    public function testSymlinkLeadingToAnAllowedRootIsFollowed(): void
    {
        $this->write($this->tempDir . '/vendor/acme/bundle/public/logo.svg', '<svg/>');
        $this->createDirectory('bundles');
        symlink($this->tempDir . '/vendor/acme/bundle/public', $this->testDocumentRoot . '/bundles/acme');

        $this->assertNull((new StaticFiles())->resolve($this->documentRootRealPath, '/bundles/acme/logo.svg'));
        $this->assertSame(
            [
                (string) realpath($this->tempDir . '/vendor/acme/bundle/public/logo.svg'),
                'image/svg+xml',
            ],
            (new StaticFiles([$this->tempDir]))->resolve($this->documentRootRealPath, '/bundles/acme/logo.svg')
        );
    }

    public function testEveryAllowedRootIsTried(): void
    {
        $this->write($this->tempDir . '/first/a.css', '');
        $this->write($this->tempDir . '/second/b.css', '');
        symlink($this->tempDir . '/second/b.css', $this->testDocumentRoot . '/b.css');

        $staticFiles = new StaticFiles([$this->tempDir . '/first', $this->tempDir . '/second/']);

        $this->assertSame(
            [(string) realpath($this->tempDir . '/second/b.css'), 'text/css; charset=UTF-8'],
            $staticFiles->resolve($this->documentRootRealPath, '/b.css')
        );
    }

    public function testAllowedRootGivenAsASymlinkIsResolved(): void
    {
        $this->write($this->tempDir . '/releases/1/shared.css', '');
        symlink($this->tempDir . '/releases/1', $this->tempDir . '/current');
        symlink($this->tempDir . '/releases/1/shared.css', $this->testDocumentRoot . '/shared.css');

        $staticFiles = new StaticFiles([$this->tempDir . '/current']);

        $this->assertNotNull($staticFiles->resolve($this->documentRootRealPath, '/shared.css'));
    }

    public function testSymlinkToADirectoryNextToAnAllowedRootIsRefused(): void
    {
        mkdir($this->tempDir . '/shared');
        $this->write($this->tempDir . '/shared-private/app.css', 'private');
        symlink($this->tempDir . '/shared-private/app.css', $this->testDocumentRoot . '/link.css');

        $staticFiles = new StaticFiles([$this->tempDir . '/shared']);

        $this->assertNull($staticFiles->resolve($this->documentRootRealPath, '/link.css'));
    }

    #[DataProvider('refusedSymlinkTargetsProvider')]
    public function testSymlinkWithAnAllowedNameDoesNotGiveAccessToARefusedFile(string $target): void
    {
        $this->write($this->tempDir . '/' . $target, 'secret');
        symlink($this->tempDir . '/' . $target, $this->testDocumentRoot . '/link.css');

        $staticFiles = new StaticFiles([$this->tempDir]);

        $this->assertNull($staticFiles->resolve($this->documentRootRealPath, '/link.css'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedSymlinkTargetsProvider(): iterable
    {
        yield 'hidden file' => ['.env'];
        yield 'hidden file with an allowed extension' => ['.auth.json'];
        yield 'extension that is not in the list' => ['config/services.yaml'];
        yield 'PHP script' => ['src/Kernel.php'];
        yield 'file without extension' => ['bin/console'];
        yield 'file in a hidden directory' => ['.idea/workspace.xml'];
        yield 'file in a nested hidden directory' => ['node_modules/.cache/app.css'];
    }

    public function testHiddenDirectoryAboveAnAllowedRootDoesNotMatter(): void
    {
        $this->write($this->tempDir . '/.store/package/app.css', '');
        symlink($this->tempDir . '/.store/package/app.css', $this->testDocumentRoot . '/package.css');

        // Hidden when seen from the first root, not from the second one
        $staticFiles = new StaticFiles([$this->tempDir, $this->tempDir . '/.store/package']);

        $this->assertNotNull($staticFiles->resolve($this->documentRootRealPath, '/package.css'));
        $this->assertNull((new StaticFiles([$this->tempDir]))->resolve($this->documentRootRealPath, '/package.css'));
    }

    public function testMissingAllowedRootThrows(): void
    {
        $staticFiles = new StaticFiles([$this->tempDir . '/missing']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('The allowed root "%s/missing" does not exist or is not a directory.', $this->tempDir));

        $staticFiles->resolve($this->documentRootRealPath, '/app.css');
    }

    public function testAllowedRootThatIsAFileThrows(): void
    {
        $staticFiles = new StaticFiles([$this->testDocumentRoot . '/app.css']);

        $this->expectException(RuntimeException::class);

        // Thrown for any path, so that the mistake doesn't wait for a symbolic link to show
        $staticFiles->resolve($this->documentRootRealPath, '/missing.css');
    }

    public function testEmptyAllowedRootThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An allowed root cannot be an empty string.');

        new StaticFiles(['']);
    }

    public function testOnlyTheGivenContentTypesAreServed(): void
    {
        $this->write($this->testDocumentRoot . '/notes.md', '');

        $staticFiles = new StaticFiles(contentTypes: [
            'md' => 'text/markdown',
        ]);

        $this->assertSame(
            [$this->documentRootRealPath . DIRECTORY_SEPARATOR . 'notes.md', 'text/markdown'],
            $staticFiles->resolve($this->documentRootRealPath, '/notes.md')
        );
        $this->assertNull($staticFiles->resolve($this->documentRootRealPath, '/app.css'));
    }

    public function testContentTypesCanExtendTheDefaultOnes(): void
    {
        $this->write($this->testDocumentRoot . '/notes.md', '');

        $staticFiles = new StaticFiles(contentTypes: StaticFiles::DEFAULT_CONTENT_TYPES + [
            'md' => 'text/markdown',
        ]);

        $this->assertNotNull($staticFiles->resolve($this->documentRootRealPath, '/notes.md'));
        $this->assertNotNull($staticFiles->resolve($this->documentRootRealPath, '/app.css'));
    }

    public function testContentTypeExtensionsAreNormalized(): void
    {
        $this->write($this->testDocumentRoot . '/notes.md', '');
        $this->write($this->testDocumentRoot . '/archive.7z', '');
        $this->write($this->testDocumentRoot . '/part.123', '');

        $staticFiles = new StaticFiles(contentTypes: [
            '.MD' => 'text/markdown',
            '7Z' => 'application/x-7z-compressed',
            // PHP turns this key into an integer
            '123' => 'application/octet-stream',
        ]);

        $this->assertNotNull($staticFiles->resolve($this->documentRootRealPath, '/notes.md'));
        $this->assertNotNull($staticFiles->resolve($this->documentRootRealPath, '/archive.7z'));
        $this->assertNotNull($staticFiles->resolve($this->documentRootRealPath, '/part.123'));
    }

    public function testNoContentTypeMeansNothingIsServed(): void
    {
        $this->assertNull((new StaticFiles(contentTypes: []))->resolve($this->documentRootRealPath, '/app.css'));
    }

    /**
     * @param array<array-key, string> $contentTypes
     */
    #[DataProvider('invalidContentTypesProvider')]
    public function testInvalidContentTypeThrows(array $contentTypes): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A content type needs a file extension and a value.');

        new StaticFiles(contentTypes: $contentTypes);
    }

    /**
     * @return iterable<string, array{array<array-key, string>}>
     */
    public static function invalidContentTypesProvider(): iterable
    {
        yield 'empty extension' => [[
            '' => 'text/plain',
        ]];
        yield 'extension that is only a dot' => [[
            '.' => 'text/plain',
        ]];
        yield 'empty value' => [[
            'txt' => '',
        ]];
    }

    /**
     * The types of an array are not checked when it is given.
     */
    #[DataProvider('invalidContentTypeValuesProvider')]
    public function testContentTypeThatCanNotBeAHeaderThrows(mixed $contentType, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // @phpstan-ignore argument.type (the type is not checked at runtime)
        new StaticFiles(contentTypes: [
            'txt' => $contentType,
        ]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidContentTypeValuesProvider(): iterable
    {
        yield 'an integer' => [5, 'The content type of "txt" must be a string, int given.'];
        yield 'an array' => [['text/plain'], 'The content type of "txt" must be a string, array given.'];
        yield 'null' => [null, 'The content type of "txt" must be a string, null given.'];

        foreach (["\r", "\n", "\0"] as $character) {
            yield 'the character ' . ord($character) => ['text/plain' . $character . 'X-A: 1', 'The content type of "txt" must not contain a CR, LF or NUL character.'];
        }
    }

    #[DataProvider('extensionsWithADotProvider')]
    public function testContentTypeExtensionWithADotThrows(string $extension, string $normalizedExtension): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('"%s" is not a file extension: an extension has no dot.', $normalizedExtension));

        new StaticFiles(contentTypes: [
            $extension => 'application/octet-stream',
        ]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function extensionsWithADotProvider(): iterable
    {
        yield 'double extension' => ['tar.gz', 'tar.gz'];
        yield 'double extension after a leading dot' => ['.D.TS', 'd.ts'];
        yield 'trailing dot' => ['css.', 'css.'];
    }

    #[DataProvider('phpExtensionsProvider')]
    public function testPhpCannotBeAStaticFileExtension(string $extension): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHP scripts are executed: "php" cannot be a static file extension.');

        new StaticFiles(contentTypes: [
            $extension => 'text/plain',
        ]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function phpExtensionsProvider(): iterable
    {
        yield 'lowercase' => ['php'];
        yield 'uppercase' => ['PHP'];
        yield 'leading dot' => ['.php'];
    }

    public function testDefaultContentTypesUseLowercaseExtensions(): void
    {
        foreach (array_keys(StaticFiles::DEFAULT_CONTENT_TYPES) as $extension) {
            $this->assertSame(strtolower($extension), $extension);
        }

        $this->assertArrayNotHasKey('php', StaticFiles::DEFAULT_CONTENT_TYPES);
    }

    private function assertResolvesTo(string $expectedFile, StaticFiles $staticFiles, string $path): void
    {
        $resolved = $staticFiles->resolve($this->documentRootRealPath, $path);

        $this->assertNotNull($resolved);
        $this->assertSame((string) realpath($this->testDocumentRoot . '/' . $expectedFile), $resolved[0]);
    }

    private function write(string $file, string $content): void
    {
        $directory = dirname($file);

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($file, $content);
    }
}
