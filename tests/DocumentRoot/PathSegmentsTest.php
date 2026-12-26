<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\DocumentRoot;

use n5s\HttpCli\DocumentRoot\PathSegments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PathSegmentsTest extends TestCase
{
    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('pathsProvider')]
    public function testNormalize(string $path, ?array $expected): void
    {
        $this->assertSame($expected, PathSegments::normalize($path));
    }

    /**
     * @return iterable<string, array{string, list<string>|null}>
     */
    public static function pathsProvider(): iterable
    {
        yield 'empty path' => ['', []];
        yield 'root' => ['/', []];
        yield 'single segment' => ['index.php', ['index.php']];
        yield 'leading separator' => ['/index.php', ['index.php']];
        yield 'nested path' => ['assets/css/app.css', ['assets', 'css', 'app.css']];
        yield 'repeated separators' => ['assets//css///app.css', ['assets', 'css', 'app.css']];
        yield 'trailing separator' => ['assets/css/', ['assets', 'css']];
        yield 'dot segments' => ['./assets/./app.css', ['assets', 'app.css']];
        yield 'parent segment inside the root' => ['assets/css/../app.css', ['assets', 'app.css']];
        yield 'parent segment back to the root' => ['assets/..', []];
        yield 'parent segment then a file' => ['assets/../app.css', ['app.css']];
        yield 'parent segment above the root' => ['../app.css', null];
        yield 'parent segment above the root after a directory' => ['assets/../../app.css', null];
        yield 'parent segment above the root after a dot' => ['./../app.css', null];
        yield 'segment that only looks like a parent' => ['.../app.css', ['...', 'app.css']];
        yield 'hidden file' => ['.env', ['.env']];
    }

    #[TestWith(['', true])]
    #[TestWith(['/', true])]
    #[TestWith(['/docs/', true])]
    #[TestWith(['/docs/.', true])]
    #[TestWith(['/docs/..', true])]
    #[TestWith(['.', true])]
    #[TestWith(['/docs', false])]
    #[TestWith(['/docs/...', false])]
    #[TestWith(['/docs/a.', false])]
    #[TestWith(["/docs/\n", false])]
    public function testIsDirectory(string $path, bool $expected): void
    {
        $this->assertSame($expected, PathSegments::isDirectory($path));
    }
}
