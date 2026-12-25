<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ArchitectureTest extends TestCase
{
    /**
     * Folders of `src/`, with the other folders and the classes of the root each one can use.
     */
    private const array DEPENDENCIES = [
        'Bridge' => ['Client', 'Exception', 'Request', 'Response', 'Server'],
        'DocumentRoot' => ['Exception'],
        'Exception' => [],
        'Request' => [],
        'Response' => [],
        'Runtime' => [],
        'Server' => ['DocumentRoot', 'Exception', 'Request', 'Response'],
    ];

    private const string LIBRARY_IMPORT = '/^use (?:function |const )?(?!n5s\\\\)(\w+\\\\.+);/m';

    private const string SOURCE_DIRECTORY = __DIR__ . '/../../src/';

    public function testEveryFolderIsDeclared(): void
    {
        $directories = array_map(basename(...), glob(self::SOURCE_DIRECTORY . '*', GLOB_ONLYDIR) ?: []);

        $this->assertSame(array_keys(self::DEPENDENCIES), $directories);
    }

    public function testOnlyTheClientIsAtTheRoot(): void
    {
        $this->assertSame(['Client.php'], array_map(basename(...), glob(self::SOURCE_DIRECTORY . '*.php') ?: []));
    }

    /**
     * @param list<string> $dependencies
     */
    #[DataProvider('provideDependencies')]
    public function testAFolderOnlyUsesItsDependencies(string $directory, array $dependencies): void
    {
        $used = self::matchAll('/\bn5s\\\\HttpCli\\\\(\w+)/', self::getSourceFiles($directory));

        $this->assertSame([], array_values(array_diff($used, [$directory, ...$dependencies])));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideDependencies(): iterable
    {
        foreach (self::DEPENDENCIES as $directory => $dependencies) {
            yield $directory => [$directory, $dependencies];
        }
    }

    /**
     * The other tests read the name of the folder after the one of the library, that an alias or a group would hide.
     */
    public function testNoFolderImportsTheWholeLibrary(): void
    {
        $files = array_merge(...array_map(self::getSourceFiles(...), array_keys(self::DEPENDENCIES)));

        $this->assertSame([], self::matchAll('/\b(n5s\\\\HttpCli\b(?!\\\\\w).*)/', $files));
    }

    /**
     * Nor a part of it, by an alias or a group too.
     */
    public function testAnImportNamesOneClass(): void
    {
        $imports = self::matchAll('/^use n5s\\\\HttpCli\\\\([\w\\\\]+)/m', self::getSourceFiles());

        $this->assertNotSame([], $imports);
        $this->assertSame([], array_values(array_filter($imports, static fn (string $name): bool => ! is_file(self::SOURCE_DIRECTORY . str_replace('\\', '/', $name) . '.php'))));
    }

    public function testABridgeDoesNotUseAnother(): void
    {
        foreach (glob(self::SOURCE_DIRECTORY . 'Bridge/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $bridge = basename($directory);

            $this->assertSame([$bridge], self::matchAll('/\bn5s\\\\HttpCli\\\\Bridge\\\\(\w+)/', self::getSourceFiles('Bridge/' . $bridge)));
        }
    }

    public function testABridgeOnlyKnowsThePendingResponsesOfTheServers(): void
    {
        $this->assertSame(['PendingResponse'], self::matchAll('/\bn5s\\\\HttpCli\\\\Server\\\\([\w\\\\]+)/', self::getSourceFiles('Bridge')));
    }

    /**
     * What the servers are made of doesn't know them.
     */
    #[DataProvider('providePartsOfTheServers')]
    public function testAPartOfTheServersDoesNotUseTheRest(string $directory): void
    {
        $this->assertSame([$directory], self::matchAll('/\bn5s\\\\HttpCli\\\\Server\\\\(\w+)/', self::getSourceFiles('Server/' . $directory)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providePartsOfTheServers(): iterable
    {
        foreach (glob(self::SOURCE_DIRECTORY . 'Server/*', GLOB_ONLYDIR) ?: [] as $directory) {
            yield basename($directory) => [basename($directory)];
        }
    }

    public function testTheClientDoesNotUseABridge(): void
    {
        $this->assertSame([], self::matchAll('/\bn5s\\\\HttpCli\\\\(Bridge)/', [self::SOURCE_DIRECTORY . 'Client.php']));
    }

    public function testAFolderNameSaysWhatItHolds(): void
    {
        $names = array_map(static fn (string $file): string => basename(dirname($file)), self::getSourceFiles());

        $this->assertSame([], array_values(array_intersect($names, ['Helper', 'Helpers', 'Internal', 'Util', 'Utils'])));
    }

    /**
     * PHP loads these files next to the script, without Composer.
     */
    public function testTheRuntimeUsesNoLibrary(): void
    {
        $this->assertSame([], self::matchAll(self::LIBRARY_IMPORT, self::getSourceFiles('Runtime')));
    }

    /**
     * The HTTP clients are optional: a class outside a bridge must work without them.
     */
    public function testOnlyTheBridgesUseAnHttpClient(): void
    {
        $files = array_diff(self::getSourceFiles(), self::getSourceFiles('Bridge'));
        $imports = self::matchAll(self::LIBRARY_IMPORT, $files);

        $this->assertNotSame([], $imports);
        $this->assertSame([], preg_grep('/^Symfony\\\\Component\\\\Process\\\\/', $imports, PREG_GREP_INVERT));
    }

    /**
     * @return list<string>
     */
    private static function getSourceFiles(string $directory = ''): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::SOURCE_DIRECTORY . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            $files[] = (string) $file->getRealPath();
        }

        return $files;
    }

    /**
     * @param array<string> $files
     * @return list<string> What the first group of the pattern matches in the files
     */
    private static function matchAll(string $pattern, array $files): array
    {
        $values = [];
        foreach ($files as $file) {
            preg_match_all($pattern, (string) file_get_contents($file), $matches);
            $values = [...$values, ...$matches[1]];
        }

        return array_values(array_unique($values));
    }
}
