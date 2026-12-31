<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Server;

use InvalidArgumentException;
use n5s\HttpCli\DocumentRoot\Script;
use n5s\HttpCli\Exception\TransportException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\TransferOptions;
use n5s\HttpCli\Server\Connection\Connection;
use n5s\HttpCli\Server\PhpCgiServer;
use n5s\HttpCli\Server\Process\TemporaryDirectory;
use n5s\HttpCli\Server\ServerInterface;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/**
 * What changes when the processes of php-cgi are kept between the requests, and what must not.
 */
final class PhpCgiServerMaxRequestsTest extends AbstractServerTestCase
{
    /**
     * A php.ini for a site that never changes, with what would hide a change
     */
    private const array PRODUCTION_SETTINGS = [
        'opcache.enable=1',
        'opcache.validate_timestamps=0',
        'opcache.revalidate_freq=60',
        'opcache.revalidate_path=0',
        'opcache.file_update_protection=0',
        'opcache.enable_file_override=1',
        'realpath_cache_size=4096K',
        'realpath_cache_ttl=600',
        'user_ini.cache_ttl=300',
    ];

    /**
     * Starts each script that has to tell which process runs it
     */
    private const string PID = '<?php echo getmypid(), " "; ';

    #[TestWith([1, 2, [0, 1]])]
    #[TestWith([3, 5, [0, 0, 0, 1, 1]])]
    public function testAProcessIsReplacedAfterItsLastRequest(int $maxRequests, int $count, array $expected): void
    {
        $this->createTestFile('index', self::PID);
        $server = $this->createServer(maxRequests: $maxRequests);
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->getProcessId($this->send($server, new Request('GET', '/')));
        }

        $this->assertSame($expected, array_map(static fn (int $id): int|false => array_search($id, array_values(array_unique($ids)), true), $ids));
        // A process that has answered its last request has ended
        $ended = array_diff(array_unique($ids), $count % $maxRequests === 0 ? [] : [$ids[$count - 1]]);
        $this->assertSame([], self::getRunningIds($ended));
    }

    /**
     * php-cgi has a limit of 500 when nothing is said.
     */
    public function testAProcessCanHaveNoLimit(): void
    {
        $this->createTestFile('index', self::PID);
        $server = $this->createServer();
        $ids = [];
        $start = microtime(true);

        for ($i = 0; $i < 510; $i++) {
            $ids[$this->getProcessId($this->send($server, new Request('GET', '/')))] = true;
        }

        $this->assertCount(1, $ids);
        // Less than a second in fact, but not when each request waits a little for the end of the process
        $this->assertLessThan(15.0, microtime(true) - $start);
    }

    /**
     * php-cgi would read another number.
     */
    public function testALimitThatIsTooLargeForPhpCgi(): void
    {
        $this->createTestFile('index', self::PID);
        $server = $this->createServer(maxRequests: PHP_INT_MAX);

        $this->assertSame(
            $this->getProcessId($this->send($server, new Request('GET', '/'))),
            $this->getProcessId($this->send($server, new Request('GET', '/')))
        );
    }

    public function testRefusesANegativeNumberOfRequests(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The maximum number of requests must be positive, or 0 for no limit.');

        $this->createServer(maxRequests: -1);
    }

    public function testNothingOfTheRequestGoesToTheNextOne(): void
    {
        $this->createTestFile('index', self::PID . <<<'PHP'
            $server = $_SERVER;
            unset($server['REQUEST_TIME'], $server['REQUEST_TIME_FLOAT']);
            echo json_encode([
                $server, $_GET, $_POST, $_COOKIE, $_FILES, $_REQUEST, getenv(), file_get_contents('php://input'), getallheaders(),
                getcwd(), umask(), ini_get('memory_limit'), setlocale(LC_ALL, '0'), date_default_timezone_get(), error_reporting(),
                defined('LEFT'), isset($GLOBALS['left']), function_exists('left'), stream_get_wrappers(), libxml_use_internal_errors(),
                ini_get('max_execution_time'), headers_list(), ob_get_level(), get_include_path(), error_get_last(), session_status(),
                ignore_user_abort(), mb_internal_encoding(),
            ]);
            if (isset($_POST['change'])) {
                putenv('LEFT=1');
                $_ENV['LEFT'] = $_SERVER['LEFT'] = $GLOBALS['left'] = 1;
                define('LEFT', 1);
                eval('function left() {} class Left {}');
                chdir('/');
                umask(0);
                ini_set('memory_limit', '99M');
                setlocale(LC_ALL, 'C.UTF-8', 'en_US.UTF-8');
                date_default_timezone_set('Asia/Tokyo');
                error_reporting(0);
                stream_wrapper_register('left', 'Left');
                stream_wrapper_unregister('file');
                libxml_use_internal_errors(true);
                set_time_limit(7);
                ignore_user_abort(true);
                mb_internal_encoding('ISO-8859-1');
                set_include_path('/');
                session_start();
                register_shutdown_function(static function (): void { chdir('/'); });
                ob_start();
                echo $left;
                exit(3);
            }
            PHP);
        $server = $this->createServer();
        $request = new Request('GET', '/');

        $before = $this->send($server, $request)->getContent();
        $changed = $this->send($server, new Request('POST', '/index.php/path?a=b', [
            ['Content-Type', 'multipart/form-data; boundary=B'],
            ['Cookie', 'c=d'],
            ['Authorization', 'Basic dXNlcjpwYXNz'],
            ['X-A', '1'],
        ], "--B\r\nContent-Disposition: form-data; name=\"change\"\r\n\r\n1\r\n--B\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\n\r\ncontents\r\n--B--\r\n"))->getContent();
        $after = $this->send($server, $request)->getContent();

        $this->assertStringContainsString('"PHP_AUTH_USER":"user"', $changed);
        $this->assertStringContainsString('"name":"a.txt"', $changed);
        $this->assertSame($before, $after);
        $this->assertSame((int) $before, (int) $changed);
    }

    /**
     * PHP removes what it has received, but not under another name.
     */
    public function testNothingIsLeftOnTheDiskAfterARequest(): void
    {
        $this->createTestFile('index', self::PID . <<<'PHP'
            $directory = ini_get('upload_tmp_dir');
            echo $directory, ' ', implode(',', array_diff(scandir($directory), ['.', '..']));
            if ($_FILES !== []) {
                rename($_FILES['file']['tmp_name'], $directory . '/kept');
                mkdir($directory . '/folder');
                touch($directory . '/folder/file');
            }
            PHP);
        $server = $this->createServer();

        $first = explode(' ', $this->send($server, $this->createUpload(), new TransferOptions(session: []))->getContent());

        $this->assertMatchesRegularExpression('/^php\w+,prepended,s,session$/D', $first[2]);
        $this->assertSame(['.', '..', 's'], scandir($first[1]));
        $this->assertSame([$first[0], $first[1], 'prepended,s,session'], explode(' ', $this->send($server, new Request('GET', '/'), new TransferOptions(session: []))->getContent()));
    }

    /**
     * PHP removes nothing then.
     */
    #[RequiresPhpExtension('posix')]
    public function testAScriptThatKillsItsProcess(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            if ($_FILES !== []) {
                file_put_contents(dirname(__DIR__) . '/file', $_FILES['file']['tmp_name']);
                posix_kill(getmypid(), 9);
            }
            if (isset($_GET['started'])) {
                echo str_repeat('a', 10000);
                flush();
                posix_kill(getmypid(), 9);
            }
            echo getmypid(), ' ', implode(',', array_diff(scandir(ini_get('upload_tmp_dir')), ['.', '..']));
            PHP);
        $server = $this->createServer();
        $first = $this->send($server, new Request('GET', '/'))->getContent();

        $this->assertSame(500, $this->send($server, $this->createUpload())->getStatusCode());

        $this->assertFileDoesNotExist((string) file_get_contents($this->tempDir . '/file'));
        $second = $this->send($server, new Request('GET', '/'))->getContent();
        $this->assertNotSame($first, $second);
        $this->assertStringEndsWith(' s', $second);
        $connection = $this->send($server, new Request('GET', '/?started'));
        $this->assertNotSame($second, $this->send($server, new Request('GET', '/'))->getContent());
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('PHP ended in the middle of the response.');
        $connection->getContent();
    }

    /**
     * A process with a session has one more file to run, which would show in the scripts of the other requests.
     */
    public function testEachRequestHasItsOwnSession(): void
    {
        $this->createTestFile('index', self::PID . 'if (isset($_GET["start"])) { session_start(); } echo json_encode([$_SESSION ?? null, get_included_files() === [__FILE__]]); if (isset($_GET["start"])) { $_SESSION["seen"] = true; }');
        // The headers of a session can not come after an output
        $server = $this->createServer(['-d', 'output_buffering=4096']);
        $send = function (string $url, ?array $session) use ($server): array {
            $connection = $this->send($server, new Request('GET', $url), new TransferOptions(session: $session));
            [$id, $seen] = explode(' ', $connection->getContent(), 2);

            return [$id, json_decode($seen, true), $connection->getSession()];
        };

        $first = $send('/?start', [
            'a' => 1,
        ]);
        $without = $send('/', null);
        $second = $send('/?start', [
            'b' => 2,
        ]);
        $notStarted = $send('/', [
            'c' => 3,
        ]);
        $own = $send('/?start', null);

        $this->assertSame([[[
            'a' => 1,
        ], false], [
            'a' => 1,
            'seen' => true,
        ]], array_slice($first, 1));
        $this->assertSame([[null, true], null], array_slice($without, 1));
        $this->assertSame([[[
            'b' => 2,
        ], false], [
            'b' => 2,
            'seen' => true,
        ]], array_slice($second, 1));
        $this->assertSame([[null, false], [
            'c' => 3,
        ]], array_slice($notStarted, 1));
        $this->assertSame([[[], true], null], array_slice($own, 1));
        $this->assertSame([$first[0], $first[0], $without[0]], [$second[0], $notStarted[0], $own[0]]);
        $this->assertNotSame($first[0], $without[0]);
    }

    /**
     * It is checked again for each of them.
     */
    public function testRefusesAResponseThatWasMadeWithoutTheSession(): void
    {
        $this->createTestFile('index', self::PID . 'session_start();');
        $server = $this->createServer();
        $options = new TransferOptions(session: []);
        $first = $this->send($server, new Request('GET', '/'), $options);
        $this->assertSame($first->getContent(), $this->send($server, new Request('GET', '/'), $options)->getContent());

        file_put_contents($this->testDocumentRoot . '/.user.ini', 'auto_prepend_file=');

        try {
            $this->send($server, new Request('GET', '/'), $options)->getContent();
            $this->fail('The script has not got its session');
        } catch (TransportException $e) {
            $this->assertStringContainsString('auto_prepend_file', $e->getMessage());
        }

        // The process has ended the request as the other ones, it can go on
        unlink($this->testDocumentRoot . '/.user.ini');
        $this->assertSame($first->getContent(), $this->send($server, new Request('GET', '/'), $options)->getContent());
    }

    /**
     * The same data and results as with one process for each request.
     */
    public function testTheSessionsAndTheErrorsAreTheSame(): void
    {
        $server = $this->createServer(['-d', 'log_errors=1', '-d', 'error_log=', '-d', 'memory_limit=32M']);
        $options = new TransferOptions(session: []);
        $this->createTestFile('id', self::PID);
        $id = $this->send($server, new Request('GET', '/id.php'), $options)->getContent();

        foreach (PhpCgiServerTest::provideSessions() as $name => [$session, $code, $expected, $content]) {
            $this->createTestFile('index', '<?php ini_set("display_errors", "1"); ' . $code);

            $connection = $this->send($server, new Request('GET', '/'), new TransferOptions(session: $session));

            $this->assertSame([$content, $expected], [$connection->getContent(), $connection->getSession()], $name);
        }

        foreach (PhpCgiServerTest::provideFatalErrors() as $name => [$code, $message]) {
            $this->createTestFile('index', '<?php ' . $code);

            $connection = $this->send($server, new Request('GET', '/'), $options);

            $this->assertSame([500, ''], [$connection->getStatusCode(), $connection->getContent()], $name);
            $this->assertSame(1, substr_count($connection->getErrorOutput(), $message), $name);
        }

        $this->assertSame($id, $this->send($server, new Request('GET', '/id.php'), $options)->getContent());
    }

    public function testTheErrorOutputIsTheOneOfTheRequest(): void
    {
        $this->createTestFile('index', self::PID . 'if (isset($_GET["a"])) { error_log("logged " . $_GET["a"]); register_shutdown_function(static fn () => file_put_contents("php://stderr", "direct " . $_GET["a"] . str_repeat("b", 60000))); }');
        $server = $this->createServer(['-d', 'log_errors=1', '-d', 'error_log=']);
        $ids = [];

        foreach (['1', '2', null, '3'] as $a) {
            $connection = $this->send($server, new Request('GET', $a === null ? '/' : '/?a=' . $a));
            $ids[] = $this->getProcessId($connection);
            $this->assertSame($a === null ? '' : "logged {$a}\ndirect {$a}" . str_repeat('b', 60000), $connection->getErrorOutput());
        }

        $this->assertCount(1, array_unique($ids));
    }

    /**
     * It has the error output of PHP.
     */
    public function testAProgramThatTheScriptLeavesDoesNotWriteInTheNextResponse(): void
    {
        $written = $this->tempDir . '/written';
        $this->createTestFile('index', self::PID . 'if (isset($_GET["size"])) { exec("(sleep 0.1; head -c " . (int) $_GET["size"] . " /dev/zero >&2; touch " . escapeshellarg(dirname(__DIR__) . "/written") . ") > /dev/null &"); }');
        $server = $this->createServer();
        $id = $this->getProcessId($this->send($server, new Request('GET', '/?size=10')));
        $wait = static function (callable $do) use ($written): void {
            for ($end = microtime(true) + 10; ! is_file($written) && microtime(true) < $end;) {
                $do();
                usleep(10_000);
            }
        };

        // Nothing is read while the process waits for a request
        $wait(static fn () => null);
        $connection = $this->send($server, new Request('GET', '/'));
        $this->assertSame([$id, ''], [$this->getProcessId($connection), $connection->getErrorOutput()]);

        // The pipe is full then, and the rest comes while other scripts run: nobody can tell who writes. More than 1 MB,
        // because the head of uutils, on Ubuntu, makes the pipe that large.
        unlink($written);
        $this->send($server, new Request('GET', '/?size=2000000'));
        usleep(300_000);
        $this->assertFileDoesNotExist($written);
        $wait(fn () => $this->assertSame($id, $this->getProcessId($this->send($server, new Request('GET', '/')))));

        $this->assertFileExists($written);
        $connection = $this->send($server, new Request('GET', '/'));
        $this->assertSame([$id, ''], [$this->getProcessId($connection), $connection->getErrorOutput()]);
    }

    /**
     * php-cgi reads the php.ini of the directory where it starts.
     */
    public function testAProcessHasOneDocumentRoot(): void
    {
        $server = $this->createServer(env: [
            'PHPRC' => false,
        ]);
        $results = [];

        foreach (['a', 'b', 'a', 'b'] as $name) {
            $documentRoot = $this->createDirectory($name);
            file_put_contents($documentRoot . '/php.ini', 'user_agent=' . $name);
            $file = $this->createTestFile($name . '/index', self::PID . 'echo basename(getcwd()), ini_get("user_agent"); chdir("/");');
            $connection = $server->start(new Request('GET', '/'), new Script((string) realpath($file), '/index.php'), $documentRoot, []);
            $this->wait($server, $connection);
            $results[] = explode(' ', $connection->getContent());
        }

        $this->assertSame(['aa', 'bb', 'aa', 'bb'], array_column($results, 1));
        $this->assertSame([$results[0][0], $results[1][0]], [$results[2][0], $results[3][0]]);
        $this->assertNotSame($results[0][0], $results[1][0]);
    }

    public function testSeesTheFilesAsTheyAre(): void
    {
        mkdir($this->tempDir . '/first');
        mkdir($this->tempDir . '/second');
        file_put_contents($this->tempDir . '/second/included.php', '<?php return "second";');
        file_put_contents($this->tempDir . '/second/included-once.php', '<?php return "second";');
        $this->createTestFile('index', self::PID . <<<'PHP'
            set_include_path(dirname(__DIR__) . '/first:' . dirname(__DIR__) . '/second');
            echo json_encode([
                include __DIR__ . '/edited.php', include __DIR__ . '/old.php', include __DIR__ . '/link.php', include 'included.php', include_once 'included-once.php',
                file_exists(__DIR__ . '/removed.php') ? include __DIR__ . '/removed.php' : 'removed', realpath(__DIR__ . '/link.php') === __DIR__ . '/' . include(__DIR__ . '/link.php'),
            ]);
            PHP);
        $this->createTestFile('edited', '<?php return 1;');
        $this->createTestFile('old', '<?php return 1;');
        $this->createTestFile('a', '<?php return "a.php";');
        $this->createTestFile('b', '<?php return "b.php";');
        $this->createTestFile('removed', '<?php return "here";');
        foreach (['old', 'a', 'removed', 'index'] as $name) {
            touch($this->testDocumentRoot . '/' . $name . '.php', time() - 100);
        }
        touch($this->testDocumentRoot . '/b.php', time() - 200);
        touch($this->tempDir . '/second/included.php', time() - 100);
        touch($this->tempDir . '/second/included-once.php', time() - 100);
        symlink('a.php', $this->testDocumentRoot . '/link.php');
        $server = $this->createServerWithIniFile(self::PRODUCTION_SETTINGS);
        $results = [];
        $send = function () use ($server, &$results): void {
            $results[] = explode(' ', $this->send($server, new Request('GET', '/'))->getContent(), 2);
        };

        // Twice: opcache keeps nothing the first time
        $send();
        $send();
        // The two changes of a file are in the same second
        usleep((int) (1e6 * max(0, fmod(microtime(true), 1) - 0.5)) === 0 ? 0 : 600_000);
        $this->createTestFile('edited', '<?php return 2;');
        $this->createTestFile('old', '<?php return 2;');
        $send();
        $this->createTestFile('edited', '<?php return 3;');
        $this->createTestFile('old', '<?php return 3;');
        unlink($this->testDocumentRoot . '/link.php');
        symlink('b.php', $this->testDocumentRoot . '/link.php');
        unlink($this->testDocumentRoot . '/removed.php');
        file_put_contents($this->tempDir . '/first/included.php', '<?php return "first";');
        file_put_contents($this->tempDir . '/first/included-once.php', '<?php return "first";');
        $send();

        $this->assertSame([
            '[1,1,"a.php","second","second","here",true]',
            '[1,1,"a.php","second","second","here",true]',
            '[2,2,"a.php","second","second","here",true]',
            '[3,3,"b.php","first","first","removed",true]',
        ], array_column($results, 1));
        $this->assertCount(1, array_unique(array_column($results, 0)));
    }

    /**
     * As when a new release of a site replaces the last one: no file of the last one is used.
     */
    public function testSeesTheNewTargetOfALink(): void
    {
        foreach (['1', '2'] as $release) {
            $this->createDirectory('releases/' . $release);
            foreach (['relative', 'absolute', 'once', 'absolute-once'] as $name) {
                $file = $this->createTestFile("releases/{$release}/{$name}", '<?php echo "' . $release . '";');
                touch($file, time() - 100);
            }
            $file = $this->createTestFile("releases/{$release}/index", self::PID . 'echo "' . $release . '"; include "relative.php"; include __DIR__ . "/absolute.php"; require_once "once.php"; require_once __DIR__ . "/absolute-once.php";');
            touch($file, time() - 100);
        }
        $server = $this->createServerWithIniFile(self::PRODUCTION_SETTINGS);
        $results = [];

        foreach (['1', '1', '2', '1'] as $release) {
            @unlink($this->testDocumentRoot . '/current');
            symlink('releases/' . $release, $this->testDocumentRoot . '/current');
            $results[] = explode(' ', $this->send($server, new Request('GET', '/current/index.php'))->getContent());
        }

        $this->assertSame(['11111', '11111', '22222', '11111'], array_column($results, 1));
        $this->assertCount(1, array_unique(array_column($results, 0)));
    }

    public function testSeesAChangeOfAUserIniFile(): void
    {
        $this->createTestFile('index', self::PID . 'echo ini_get("user_agent");');
        $server = $this->createServerWithIniFile([...self::PRODUCTION_SETTINGS, 'user_agent="none"']);
        $file = $this->testDocumentRoot . '/.user.ini';
        $results = [];

        foreach ([null, 'a', 'b', null, 'c'] as $value) {
            $value === null ? @unlink($file) : file_put_contents($file, 'user_agent=' . $value);
            $results[] = explode(' ', $this->send($server, new Request('GET', '/'))->getContent());
        }

        $this->assertSame(['none', 'a', 'b', 'none', 'c'], array_column($results, 1));
        $this->assertCount(1, array_unique(array_column($results, 0)));
    }

    /**
     * PHP reads the preloaded files once, when it starts, and other programs can write in the cache of opcache.
     */
    public function testUsesNeitherPreloadingNorTheFileCache(): void
    {
        mkdir($this->tempDir . '/cache');
        $this->createTestFile('preload', '<?php class Preloaded {}');
        $this->createTestFile('index', '<?php echo json_encode([class_exists("Preloaded"), ini_get("opcache.file_cache"), ini_get("opcache.file_cache_only"), ini_get("opcache.enable")]);');
        touch($this->testDocumentRoot . '/index.php', time() - 100);
        $server = $this->createServerWithIniFile([
            ...self::PRODUCTION_SETTINGS,
            'opcache.preload="' . $this->testDocumentRoot . '/preload.php"',
            'opcache.file_cache="' . $this->tempDir . '/cache"',
            'opcache.file_cache_only=1',
        ]);

        // The last two are for a PHP without opcache
        $this->assertContains($this->send($server, new Request('GET', '/'))->getContent(), ['[false,"","0","1"]', '[false,null,"0","1"]', '[false,false,false,false]']);
        $this->assertSame(['.', '..'], scandir($this->tempDir . '/cache'));
    }

    /**
     * With an extension such as Xdebug or PCOV, PHP writes a warning about it in the error output when it starts.
     */
    public function testDoesNotUseTheJit(): void
    {
        $this->createTestFile('index', '<?php echo json_encode(ini_get("opcache.jit"));');
        $server = $this->createServerWithIniFile([...self::PRODUCTION_SETTINGS, 'opcache.jit=tracing', 'opcache.jit_buffer_size=16M']);

        $connection = $this->send($server, new Request('GET', '/'));

        // The last one is for a PHP without opcache
        $this->assertContains($connection->getContent(), ['"disable"', 'false']);
        $this->assertSame('', $connection->getErrorOutput());
    }

    public function testThePhpOptionsWin(): void
    {
        $this->createTestFile('index', '<?php echo ini_get("realpath_cache_size"), " ", ini_get("user_ini.cache_ttl"), " ", ini_get("opcache.enable"), " ", ini_get("opcache.revalidate_freq");');
        $server = $this->createServer(['-d', 'realpath_cache_size=1K', '-d', 'user_ini.cache_ttl=5', '-d', 'opcache.enable=0', '-d', 'opcache.revalidate_freq=7']);

        $this->assertContains($this->send($server, new Request('GET', '/'))->getContent(), ['1K 5 0 7', '1K 5  ']);
    }

    /**
     * @param string $end How the request ends
     */
    #[TestWith(['cancel'])]
    #[TestWith(['timeout'])]
    #[TestWith(['callback'])]
    public function testOnlyTheProcessOfARequestThatFailsIsStopped(string $end): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            $file = dirname(__DIR__) . '/' . $_GET['n'];
            touch($file);
            for ($i = 0; isset($_GET['wait']) && $i < 2000 && ! is_file($_GET['wait']); $i++) {
                usleep(5000);
            }
            echo getmypid(), ' ', str_repeat('a', 9000);
            flush();
            file_put_contents($file, getmypid());
            if ($_GET['n'] === 'fails') {
                sleep(30);
            }
            PHP);
        $server = $this->createServer();
        // Two processes that wait, then the requests take them
        $warm = array_map(fn (string $n): Connection => $this->start($server, new Request('GET', '/?n=' . $n)), ['warm1', 'warm2', 'warm3']);
        $this->wait($server, ...$warm);
        $ids = array_map($this->getProcessId(...), $warm);
        $exception = new RuntimeException('callback');
        $go = $this->tempDir . '/go';

        $other = $this->start($server, new Request('GET', '/?n=other&wait=' . rawurlencode($go)));
        $failing = $this->start($server, new Request('GET', '/?n=fails'), new TransferOptions(
            timeout: $end === 'timeout' ? 0.5 : 60,
            onBody: static fn () => $end === 'callback' ? throw $exception : null,
        ));
        for ($limit = microtime(true) + 10; ! $failing->isClosed() && microtime(true) < $limit;) {
            $server->select(0.01);

            if ($end === 'cancel' && is_file($this->tempDir . '/fails') && filesize($this->tempDir . '/fails') > 0) {
                $server->stop($failing);
            }
            clearstatcache();
        }
        $running = self::getRunningIds($ids);
        touch($go);
        $this->wait($server, $other);
        $next = array_map(fn (string $n): Connection => $this->start($server, new Request('GET', '/?n=' . $n)), ['next1', 'next2', 'next3']);
        $this->wait($server, ...$next);

        $this->assertTrue($failing->isClosed());
        $this->assertCount(2, $running);
        $this->assertContains($this->getProcessId($other), $running);
        $nextIds = array_map($this->getProcessId(...), $next);
        $this->assertCount(3, array_unique($nextIds));
        $this->assertSame([], array_values(array_diff($running, $nextIds)));
        $this->expectException($end === 'callback' ? RuntimeException::class : TransportException::class);
        $failing->getContent();
    }

    /**
     * Without an error, and without running a script twice.
     *
     * @param string $code What happens to a process that waits, with its $id, its $parentId and its $directory
     */
    #[RequiresPhpExtension('posix')]
    #[TestWith(['posix_kill($id, 9);'])]
    #[TestWith(['posix_kill($id, 9); usleep(100000);'])]
    // The shell that watches it, and that has to kill it
    #[TestWith(['posix_kill($parentId, 15); for ($i = 0; $i < 5000 && posix_kill($id, 0); $i++) { usleep(1000); }'])]
    #[TestWith(['unlink($directory . "/s");'])]
    #[TestWith(['unlink($directory . "/s"); rmdir($directory);'])]
    public function testAProcessThatEndsWhileItWaitsIsReplaced(string $code): void
    {
        $this->createTestFile('index', self::PID . 'echo ini_get("upload_tmp_dir"), " ", posix_getppid(); file_put_contents(dirname(__DIR__) . "/log", "run ", FILE_APPEND);');
        $server = $this->createServer();
        $options = new TransferOptions(session: []);
        [$id, $directory, $parentId] = explode(' ', $this->send($server, new Request('GET', '/'), $options)->getContent());
        $this->assertStringContainsString('/n5s-http-cli-', $directory);
        $this->assertGreaterThan(1, (int) $parentId);
        $end = static function (int $id, int $parentId, string $directory) use ($code): void {
            eval($code);
        };

        $end((int) $id, (int) $parentId, $directory);
        $content = $this->send($server, new Request('GET', '/'), $options)->getContent();

        $this->assertStringStartsNotWith($id . ' ', $content);
        $this->assertSame('run run ', file_get_contents($this->tempDir . '/log'));
        $this->assertSame([], self::getRunningIds([(int) $id]));
        $this->assertDirectoryDoesNotExist($directory);
    }

    /**
     * As with a crash while PHP frees the memory, once the response is sent.
     */
    #[RequiresPhpExtension('posix')]
    public function testAProcessThatEndsAfterTheResponseIsReplaced(): void
    {
        // php-cgi ends after the request then
        $this->createTestFile('index', self::PID . 'file_put_contents(dirname(__DIR__) . "/log", "run ", FILE_APPEND); if (isset($_GET["end"])) { posix_kill(getmypid(), 15); }');
        $server = $this->createServer();
        $ids = [];

        // The next request comes before or after the end
        for ($i = 0; $i < 4; $i++) {
            $ids[] = $this->getProcessId($this->send($server, new Request('GET', '/?end')));
            usleep($i * 500);
        }

        $this->assertCount(4, array_unique($ids));
        $this->assertSame(str_repeat('run ', 4), file_get_contents($this->tempDir . '/log'));
    }

    /**
     * It is also the largest number of processes, but the requests whose callback runs have one more.
     */
    public function testTheLimitIsTheOneOfTheProcesses(): void
    {
        $this->createTestFile('index', self::PID . 'usleep(20000);');
        $server = $this->createServer();
        $start = fn (TransferOptions $options = new TransferOptions()): Connection => $this->start($server, new Request('GET', '/'), $options, 2);

        $connections = array_map(static fn (): Connection => $start(), range(1, 8));
        $this->wait($server, ...$connections);
        $ids = array_unique(array_map($this->getProcessId(...), $connections));
        $this->assertCount(2, $ids);

        $inner = [];
        $options = new TransferOptions(onHeaders: function () use ($server, $start, &$inner): void {
            $inner[] = $connection = $start();
            $this->wait($server, $connection);
        });
        $connections = [$start($options), $start($options)];
        $this->wait($server, ...$connections);

        $ids = [...$ids, ...array_map($this->getProcessId(...), [...$connections, ...$inner])];
        $this->assertGreaterThan(2, count(array_unique($ids)));
        $this->assertCount(2, self::getRunningIds(array_unique($ids)));
    }

    /**
     * The request whose callback runs has one more, that doesn't take the place of the other ones.
     */
    public function testTheRequestsOfACallbackUseTheSameProcess(): void
    {
        $this->createTestFile('index', self::PID);
        $server = $this->createServer();
        $inner = [];
        $options = new TransferOptions(onHeaders: function () use ($server, &$inner): void {
            for ($i = 0; $i < 3; $i++) {
                $connection = $this->start($server, new Request('GET', '/'), maxHostConnections: 1);
                $this->wait($server, $connection);
                $inner[] = $this->getProcessId($connection);
            }
        });

        $outer = $this->start($server, new Request('GET', '/'), $options, 1);
        $this->wait($server, $outer);

        $this->assertCount(3, $inner);
        $this->assertCount(1, array_unique($inner));
        $this->assertNotSame($inner[0], $this->getProcessId($outer));
        $this->assertCount(1, self::getRunningIds([$inner[0], $this->getProcessId($outer)]));
    }

    /**
     * It doesn't wait for the caller to look at the response.
     */
    public function testAProcessThatWaitsGetsTheRequestAtOnce(): void
    {
        $this->createTestFile('index', self::PID . 'if (isset($_GET["n"])) { touch(dirname(__DIR__) . "/started"); }');
        $server = $this->createServer();
        $id = $this->getProcessId($this->send($server, new Request('GET', '/')));

        $connection = $this->start($server, new Request('GET', '/?n'));
        for ($end = microtime(true) + 10; ! is_file($this->tempDir . '/started') && microtime(true) < $end;) {
            usleep(1000);
        }

        $this->assertFileExists($this->tempDir . '/started');
        $this->wait($server, $connection);
        $this->assertSame($id, $this->getProcessId($connection));
    }

    /**
     * Nothing is left of a process that has answered its last request, even when no request like the ones it had comes.
     */
    public function testAProcessThatHasEndedLeavesNothing(): void
    {
        $this->createTestFile('index', self::PID . 'echo ini_get("upload_tmp_dir");');
        $server = $this->createServer(maxRequests: 2);
        $options = new TransferOptions(session: []);
        $this->send($server, new Request('GET', '/'), $options);
        [, $directory] = explode(' ', $this->send($server, new Request('GET', '/'), $options)->getContent());

        for ($end = microtime(true) + 10; is_dir($directory) && microtime(true) < $end;) {
            $this->send($server, new Request('GET', '/'));
            clearstatcache();
        }

        $this->assertStringContainsString('/n5s-http-cli-', $directory);
        $this->assertDirectoryDoesNotExist($directory);
    }

    /**
     * PHP gets it with other characters in the settings than in the arguments.
     */
    public function testAProcessIsKeptWhateverTheTemporaryDirectory(): void
    {
        $this->createTestFile('index', self::PID);
        // Not in the one of the test, whose path is too long for a socket
        mkdir($directory = '/tmp/' . bin2hex(random_bytes(3)) . ' "\'; $HOME`#(\\');

        try {
            $output = $this->runCallerWithProcesses(<<<'PHP'
                foreach ([1, 2, 3] as $i) {
                    $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []);
                    while (! $connection->isClosed()) {
                        $server->select(1.0);
                    }
                    echo $connection->getContent();
                }
                PHP
                , [
                    'TMPDIR' => $directory,
                ]);

            $this->assertMatchesRegularExpression('/^([1-9]\d*) \1 \1 $/D', $output);
        } finally {
            (new TemporaryDirectory($directory))->remove();
        }
    }

    /**
     * It stays below the limit when the requests can't use the ones that wait.
     */
    public function testAProcessOfAnotherKindGivesItsPlace(): void
    {
        $this->createTestFile('index', self::PID);
        $server = $this->createServer();
        $ids = [];

        foreach ([null, [], null] as $session) {
            $connection = $this->start($server, new Request('GET', '/'), new TransferOptions(session: $session), 1);
            // At once, not at the end of the request
            $this->assertSame([], self::getRunningIds($ids));
            $this->wait($server, $connection);
            $ids[] = $this->getProcessId($connection);
            $this->assertSame([end($ids)], self::getRunningIds(array_unique($ids)));
        }

        $this->assertCount(3, array_unique($ids));
    }

    /**
     * PHP doesn't read it, and what is left must not pass for the next request.
     */
    public function testABodyThatTheScriptDoesNotRead(): void
    {
        $this->createTestFile('index', self::PID . 'echo strlen($_GET["read"] ?? "" ? file_get_contents("php://input") : "");');
        $server = $this->createServer();
        $contents = [];

        foreach (['/', '/?read=1', '/'] as $url) {
            $contents[] = $this->send($server, new Request('PUT', $url, [], str_repeat('a', 3_000_000)))->getContent();
        }

        $id = (int) $contents[0];
        $this->assertSame([$id . ' 0', $id . ' 3000000', $id . ' 0'], $contents);
    }

    /**
     * With exit, the copy sends the response, then waits for another request as php-cgi does.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testDoesNotKeepAProcessThatStillRunsAScript(): void
    {
        $this->createTestFile('index', <<<'PHP'
            <?php
            if (isset($_GET['fork'])) {
                $id = getmypid();
                if (pcntl_fork() === 0) {
                    echo $id, ' ', getmypid();
                    exit;
                }
                sleep(30);
            }
            echo getmypid();
            PHP);
        $server = $this->createServer(['-d', 'disable_functions=']);

        [$id, $copy] = explode(' ', $this->send($server, new Request('GET', '/?fork'))->getContent());

        try {
            $this->assertSame([], self::getRunningIds([(int) $id]));
            $next = $this->getProcessId($this->send($server, new Request('GET', '/')));
            $this->assertNotContains($next, [(int) $id, (int) $copy]);
        } finally {
            // Nobody else can
            posix_kill((int) $copy, 9);
        }
    }

    public function testACloneHasItsOwnProcesses(): void
    {
        $this->createTestFile('index', self::PID . 'echo ini_get("upload_tmp_dir");');
        $server = $this->createServer();
        $request = new Request('GET', '/');
        $original = $this->send($server, $request)->getContent();

        $clone = clone $server;
        [$id, $directory] = explode(' ', $this->send($clone, $request)->getContent());
        $this->assertSame($id . ' ' . $directory, $this->send($clone, $request)->getContent());
        unset($clone);

        $this->assertStringStartsNotWith($id . ' ', $original);
        $this->assertSame([], self::getRunningIds([(int) $id]));
        $this->assertDirectoryDoesNotExist(dirname($directory));
        $this->assertSame($original, $this->send($server, $request)->getContent());
    }

    /**
     * @param string $code How it ends, with three processes that wait
     */
    #[TestWith(['unset($server); gc_collect_cycles(); echo "left:", count(glob($directory));'])]
    #[TestWith([''])]
    #[TestWith(['exit;'])]
    #[TestWith(['throw new Exception();'])]
    #[TestWith(['ini_set("memory_limit", "20M"); str_repeat("a", 1 << 28);'])]
    #[TestWith(['posix_kill(getmypid(), 9);'])]
    public function testNoProcessIsLeftWhenTheCallerEnds(string $code): void
    {
        $this->createTestFile('index', '<?php usleep(20000); echo json_encode([getmypid(), dirname(ini_get("upload_tmp_dir"))]);');

        $output = $this->runCallerWithProcesses(<<<'PHP'
            $GLOBALS['connections'] = array_map(static fn () => $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), []), [1, 2, 3]);
            foreach ($GLOBALS['connections'] as $connection) {
                while (! $connection->isClosed()) {
                    $server->select(1.0);
                }
                echo $connection->getContent(), "\n";
                [, $directory] = json_decode($connection->getContent(), true);
            }
            PHP . $code);

        $results = array_map(static fn (string $line): array => json_decode($line, true), array_slice(explode("\n", $output), 0, 3));
        $ids = array_column($results, 0);
        $directory = $results[0][1];
        $this->assertCount(3, array_unique($ids));
        $this->assertStringContainsString('/n5s-http-cli-', $directory);
        if (str_contains($code, 'posix_kill')) {
            // Only the process of the caller could remove it. The shells kill PHP meanwhile.
            (new TemporaryDirectory($directory))->remove();
            for ($end = microtime(true) + 5; self::getRunningIds($ids) !== [] && microtime(true) < $end;) {
                usleep(10_000);
            }
        }
        if (str_contains($code, 'left')) {
            $this->assertStringEndsWith('left:0', $output);
        }

        $this->assertSame([], self::getRunningIds($ids));
        $this->assertDirectoryDoesNotExist($directory);
    }

    /**
     * The copy has the processes of the original in its memory: it must neither use them nor stop them.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACopyOfTheCallerLeavesTheProcessesThatWait(): void
    {
        $this->createTestFile('index', self::PID . 'echo ini_get("upload_tmp_dir");');

        $output = $this->runCallerWithProcesses(<<<'PHP'
            $send = static function () use ($server, $script): string {
                $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), [], new n5s\HttpCli\Request\TransferOptions(session: []));
                while (! $connection->isClosed()) {
                    $server->select(1.0);
                }
                return $connection->getContent() . "\n";
            };
            echo $send();
            foreach ([false, true] as $sends) {
                $id = pcntl_fork();
                if ($id === 0) {
                    echo $sends ? $send() . $send() : '';
                    exit;
                }
                pcntl_waitpid($id, $status);
                echo $send();
            }
            PHP);

        $lines = explode("\n", trim($output));
        $this->assertCount(5, $lines, $output);
        [$first, $second, $copy, $sameCopy, $last] = $lines;
        $this->assertSame([$first, $first], [$second, $last]);
        $this->assertSame($copy, $sameCopy);
        $this->assertNotSame($first, $copy);
        $this->assertSame([], self::getRunningIds([(int) $first, (int) $copy]));
    }

    /**
     * PHP can't wait for a file whose number is above FD_SETSIZE, which is 1024.
     */
    #[RequiresPhpExtension('posix')]
    public function testAProcessIsKeptWithManyOpenFiles(): void
    {
        $this->createTestFile('index', self::PID);

        $output = $this->runCallerWithProcesses(<<<'PHP'
            posix_setrlimit(POSIX_RLIMIT_NOFILE, 2048, 2048);
            for ($files = []; count($files) < 1100;) {
                $files[] = fopen('/dev/null', 'r');
            }
            for ($i = 0; $i < 2; $i++) {
                $connection = $server->start(new n5s\HttpCli\Request\Request('GET', '/'), $script, dirname($script->realPath), [], new n5s\HttpCli\Request\TransferOptions(timeout: 10.0));
                while (! $connection->isClosed()) {
                    $server->select(1.0);
                }
                echo $connection->getContent();
            }
            PHP
            , [
                // Its control socket has the same limit: it aborts php-cgi
                'XDEBUG_MODE' => 'off',
            ]);

        $ids = explode(' ', trim($output));
        $this->assertCount(2, $ids, $output);
        $this->assertSame($ids[0], $ids[1]);
    }

    protected function createServer(array $phpOptions = [], array $env = [], int $maxRequests = 0): ServerInterface
    {
        return self::createServerOf(PhpCgiServer::class, $phpOptions, $env, maxRequests: $maxRequests);
    }

    /**
     * With settings that come after the ones of the machine, and before the ones of the library.
     *
     * @param list<string> $settings
     */
    private function createServerWithIniFile(array $settings): ServerInterface
    {
        mkdir($directory = $this->tempDir . '/ini');
        file_put_contents($directory . '/zz.ini', implode("\n", $settings));

        return $this->createServer(env: [
            // The empty one is the directory of the machine
            'PHP_INI_SCAN_DIR' => ':' . $directory,
        ]);
    }

    /**
     * @param array<string, string> $environment
     */
    private function runCallerWithProcesses(string $code, array $environment = []): string
    {
        return $this->runCallerOf(PhpCgiServer::class, $code, $environment, maxRequests: 0)->getOutput();
    }

    private function getProcessId(Connection $connection): int
    {
        $id = (int) $connection->getContent();
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    /**
     * @param array<int> $ids
     * @return list<int>
     */
    private static function getRunningIds(array $ids): array
    {
        // A container can have no ps
        $isRunning = function_exists('posix_kill')
            ? static fn (int $id): bool => posix_kill($id, 0)
            : static fn (int $id): bool => shell_exec('ps -o pid= -p ' . $id) !== null;

        return array_values(array_filter($ids, $isRunning));
    }
}
