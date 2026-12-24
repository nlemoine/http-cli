<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\DocumentRoot;

use n5s\HttpCli\DocumentRoot\RealPath;
use n5s\HttpCli\Tests\AbstractHttpCliTestCase;

final class RealPathTest extends AbstractHttpCliTestCase
{
    public function testResolvesTheLinksThatLeadToOtherLinks(): void
    {
        $this->createTestFile('page', '');
        symlink($this->testDocumentRoot, $this->tempDir . '/first');
        symlink($this->tempDir . '/first', $this->tempDir . '/second');
        symlink($this->tempDir . '/second/page.php', $this->tempDir . '/third.php');

        $this->assertSame(realpath($this->testDocumentRoot) . DIRECTORY_SEPARATOR . 'page.php', RealPath::resolve($this->tempDir . '/third.php'));
    }

    public function testAFileWithoutALink(): void
    {
        $path = $this->createTestFile('page', '');

        $this->assertSame(realpath($path), RealPath::resolve($path));
    }

    public function testAMissingFile(): void
    {
        $this->assertFalse(RealPath::resolve($this->tempDir . '/missing'));
    }

    public function testLinksThatLeadToEachOther(): void
    {
        mkdir($this->tempDir . '/first');
        symlink($this->tempDir . '/first', $this->tempDir . '/second');
        rmdir($this->tempDir . '/first');
        symlink($this->tempDir . '/second', $this->tempDir . '/first');

        $this->assertFalse(RealPath::resolve($this->tempDir . '/first/page.php'));
    }
}
