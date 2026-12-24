<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Runtime;

use n5s\HttpCli\Runtime\ArraySessionHandler;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * PHP can't start a session once something is printed: each test has its own process.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArraySessionHandlerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'http-cli-test-');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }

        @unlink($this->file);
    }

    #[TestWith(['php'])]
    #[TestWith(['php_binary'])]
    #[TestWith(['php_serialize'])]
    public function testTheSessionStartsWithTheGivenData(string $serializeHandler): void
    {
        ini_set('session.serialize_handler', $serializeHandler);
        $data = [
            'a' => 1,
            'b' => [
                'c' => new stdClass(),
            ],
        ];
        $this->install($data);

        $this->assertTrue(session_start());
        $this->assertEquals($data, $_SESSION);
    }

    public function testReadsTheFileWhenTheSessionStarts(): void
    {
        $this->install([
            'a' => 1,
        ]);
        file_put_contents($this->file, serialize([
            'a' => 2,
        ]));

        session_start();

        $this->assertSame([
            'a' => 2,
        ], $_SESSION);
    }

    public function testGivesTheDataBack(): void
    {
        $this->install([
            'a' => 1,
            'b' => 2,
        ]);

        session_start();
        unset($_SESSION['a']);
        $_SESSION['c'] = 3;

        $this->assertSame([
            'a' => 1,
            'b' => 2,
        ], $this->getStoredData());

        session_write_close();

        $this->assertSame([
            'b' => 2,
            'c' => 3,
        ], $this->getStoredData());
    }

    public function testASessionThatIsNotStartedLeavesTheData(): void
    {
        $this->install([
            'a' => 1,
        ]);

        $this->assertSame([
            'a' => 1,
        ], $this->getStoredData());
    }

    public function testASecondStartFindsTheDataOfTheFirst(): void
    {
        $this->install([
            'a' => 1,
        ]);

        session_start();
        $_SESSION['a'] = 2;
        session_write_close();
        session_start();

        $this->assertSame([
            'a' => 2,
        ], $_SESSION);
    }

    public function testAnAbortedSessionKeepsTheData(): void
    {
        $this->install([
            'a' => 1,
        ]);

        session_start();
        $_SESSION['a'] = 2;
        session_reset();
        $this->assertSame([
            'a' => 1,
        ], $_SESSION);
        $_SESSION['a'] = 3;
        session_abort();

        $this->assertSame([
            'a' => 1,
        ], $this->getStoredData());
    }

    public function testAnUnchangedSessionIsGivenBack(): void
    {
        ini_set('session.lazy_write', '1');
        $this->install([
            'a' => 1,
        ]);

        session_start();
        session_write_close();

        $this->assertSame([
            'a' => 1,
        ], $this->getStoredData());
    }

    public function testADestroyedSessionIsEmpty(): void
    {
        $this->install([
            'a' => 1,
        ]);

        session_start();
        $this->assertTrue(session_destroy());

        $this->assertSame([], $this->getStoredData());

        session_start();

        $this->assertSame([], $_SESSION);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testANewIdKeepsTheData(bool $deletesOldSession): void
    {
        $this->install([
            'a' => 1,
        ]);

        session_start();
        $id = session_id();
        $_SESSION['b'] = 2;
        $this->assertTrue(session_regenerate_id($deletesOldSession));
        $_SESSION['c'] = 3;

        $this->assertNotSame($id, session_id());
        session_write_close();
        $this->assertSame([
            'a' => 1,
            'b' => 2,
            'c' => 3,
        ], $this->getStoredData());
    }

    public function testKeepsTheIdOfTheRequest(): void
    {
        ini_set('session.use_strict_mode', '1');
        $this->install([]);
        session_id('abc123');

        session_start();

        $this->assertSame('abc123', session_id());
    }

    public function testCreatesAnId(): void
    {
        $this->install([]);

        session_start();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', (string) session_id());
    }

    /**
     * The client removes its file when it stops waiting. The script can still run then.
     */
    public function testNeverCreatesTheFile(): void
    {
        $this->install([
            'a' => 1,
        ]);
        session_start();
        unlink($this->file);

        $this->assertTrue(session_write_close());
        $this->assertFileDoesNotExist($this->file);
    }

    public function testAMissingFileGivesAnEmptySession(): void
    {
        $this->install([
            'a' => 1,
        ]);
        unlink($this->file);

        $this->assertTrue(session_start());
        $this->assertSame([], $_SESSION);
    }

    /**
     * PHP keeps nothing of a session that has such a key, and says it since 8.5 only.
     */
    public function testWarnsAboutAKeyThatPhpCanNotStore(): void
    {
        ini_set('session.serialize_handler', 'php');
        $this->install([
            'a|b' => 1,
            'c' => 2,
        ]);
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        });

        try {
            session_start();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $_SESSION);
        $this->assertSame([
            PHP_VERSION_ID < 80500
                ? 'The given session is lost: the "php" serialize handler can not store its keys.'
                : 'session_encode(): Failed to write session data. Data contains invalid key "a|b"',
        ], $messages);
    }

    public function testInvalidDataGivesAnEmptySession(): void
    {
        $this->install([]);
        file_put_contents($this->file, serialize('not an array'));

        $this->assertTrue(session_start());
        $this->assertSame([], $_SESSION);
    }

    /**
     * A copy of the process made by the script has the same handler, and may end after it.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testOnlyTheProcessOfTheRequestWrites(): void
    {
        $handler = $this->install([
            'a' => 1,
        ]);
        session_start();
        $_SESSION['a'] = 2;
        $processId = pcntl_fork();

        if ($processId === 0) {
            $handler->write('', '');
            posix_kill((int) getmypid(), SIGKILL);
        }

        pcntl_waitpid($processId, $status);

        $this->assertSame([
            'a' => 1,
        ], $this->getStoredData());
        session_write_close();
        $this->assertSame([
            'a' => 2,
        ], $this->getStoredData());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function install(array $data): ArraySessionHandler
    {
        file_put_contents($this->file, serialize($data));
        $handler = new ArraySessionHandler($this->file);
        $this->assertTrue(session_set_save_handler($handler, false));

        return $handler;
    }

    private function getStoredData(): mixed
    {
        return unserialize((string) file_get_contents($this->file));
    }
}
