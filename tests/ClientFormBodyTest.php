<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\GlobalsHandler;
use n5s\HttpCli\Request\RequestOptions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A form given as a raw body. The expected values are those of "php -S" and php-cgi.
 */
final class ClientFormBodyTest extends AbstractHttpCliTestCase
{
    private const string FORM = 'application/x-www-form-urlencoded';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestFile('index', '<?php echo json_encode([
            "post" => $_POST,
            "request" => $_REQUEST,
            "input" => file_get_contents("php://input"),
        ]);');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formTypeProvider(): iterable
    {
        yield 'usual' => ['Content-Type', self::FORM];
        yield 'lowercase name' => ['content-type', self::FORM];
        yield 'uppercase type' => ['Content-Type', 'APPLICATION/X-WWW-FORM-URLENCODED'];
        yield 'with a parameter' => ['Content-Type', self::FORM . '; charset=UTF-8'];
        yield 'with a parameter and no space' => ['Content-Type', self::FORM . ';charset=UTF-8'];
        yield 'given twice' => ['Content-Type', self::FORM . ', ' . self::FORM];
    }

    #[DataProvider('formTypeProvider')]
    public function testPostFillsPostAndRequest(string $name, string $type): void
    {
        $body = 'a=1&b[x]=y&c.d=+%2B&a=2&e;f=1&g';
        $post = [
            'a' => '2',
            'b' => [
                'x' => 'y',
            ],
            'c_d' => ' +',
            'e;f' => '1',
            'g' => '',
        ];

        $this->assertSame([
            'post' => $post,
            'request' => [
                'from_get' => '1',
                ...$post,
            ],
            'input' => $body,
        ], $this->send('POST', $body, [
            $name => $type,
        ], '-d request_order=GP'));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function otherRequestProvider(): iterable
    {
        yield 'PUT' => ['PUT', [
            'Content-Type' => self::FORM,
        ]];
        yield 'PATCH' => ['PATCH', [
            'Content-Type' => self::FORM,
        ]];
        yield 'DELETE' => ['DELETE', [
            'Content-Type' => self::FORM,
        ]];
        yield 'JSON' => ['POST', [
            'Content-Type' => 'application/json',
        ]];
        yield 'type that ends like the one of a form' => ['POST', [
            'Content-Type' => 'x' . self::FORM,
        ]];
        yield 'type that starts like the one of a form' => ['POST', [
            'Content-Type' => self::FORM . 'x',
        ]];
        yield 'multipart' => ['POST', [
            'Content-Type' => 'multipart/form-data; boundary=x',
        ]];
        yield 'no type' => ['POST', []];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('otherRequestProvider')]
    public function testOtherRequestsOnlyFillTheInput(string $method, array $headers): void
    {
        $this->assertSame([
            'post' => [],
            'request' => [
                'from_get' => '1',
            ],
            'input' => 'a=1',
        ], $this->send($method, 'a=1', $headers, '-d request_order=GP'));
    }

    public function testNullBytes(): void
    {
        $this->assertSame([
            'a' => "1\0z",
            'b' => '2',
            'n' => '3',
        ], $this->send('POST', "a=1\0z&b=2&n\0m=3")['post']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function separatorProvider(): iterable
    {
        yield 'semicolon and ampersand' => ['";&"'];
        yield 'ampersand and semicolon' => ['"&;"'];
    }

    #[DataProvider('separatorProvider')]
    public function testArgSeparatorIsNotForAForm(string $separator): void
    {
        $this->assertSame([
            'a' => '1;b=2',
            'c' => '3',
        ], $this->send('POST', 'a=1;b=2&c=3', iniOptions: escapeshellarg('-darg_separator.input=' . $separator))['post']);
    }

    public function testMaxInputVarsIsTheOneOfTheScript(): void
    {
        $limit = (int) ini_get('max_input_vars') + 10;
        $body = implode('&', array_map(static fn (int $i): string => "v{$i}=1", range(1, $limit)));

        $errors = [];
        // PHPUnit lowers it
        $errorLevel = error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message) use (&$errors): bool {
            // Like a framework does: an error silenced with @ is not reported
            if ((error_reporting() & $severity) !== 0) {
                $errors[] = $message;
            }

            return true;
        });

        try {
            $all = $this->send('POST', $body, iniOptions: "-d max_input_vars={$limit}");
            $limited = $this->send('POST', $body, iniOptions: '-d display_errors=0 -d max_input_vars=5');
        } finally {
            restore_error_handler();
            error_reporting($errorLevel);
        }

        $this->assertCount($limit, $all['post']);
        $this->assertCount(5, $limited['post']);
        $this->assertSame($body, $limited['input']);
        $this->assertSame([], $errors);
    }

    /**
     * A warning printed before the script would prevent it from starting its session.
     */
    public function testAFormAboveMaxInputVarsLeavesTheSession(): void
    {
        $this->createTestFile('session', '<?php $isStarted = session_start(); $_SESSION["n"]++; echo json_encode([$isStarted, count($_POST), error_get_last()]);');

        $response = (new Client($this->testDocumentRoot, phpExecutable: $this->phpWithIni('-d display_errors=1 -d max_input_vars=5')))->request(
            'POST',
            'http://localhost/session.php',
            RequestOptions::create()
                ->header('Content-Type', self::FORM)
                ->body('a=1&b=1&c=1&d=1&e=1&f=1&g=1')
                ->session([
                    'n' => 41,
                ])
                ->build()
        );

        $this->assertSame('[true,5,null]', $response->getContent());
        $this->assertSame([
            'n' => 42,
        ], $response->getSession());
    }

    public function testMethodInLowercase(): void
    {
        $this->assertSame([
            'a' => '1',
        ], $this->send('post', 'a=1')['post']);
    }

    public function testGlobalsHandlerSeesAndChangesTheForm(): void
    {
        $handler = new class() implements GlobalsHandler {
            /**
             * @var array<string, mixed>
             */
            public array $post = [];

            public function handle(array &$globals): void
            {
                $this->post = $globals['_POST'];
                $globals['_POST']['added'] = 'by handler';
            }
        };

        $received = $this->send('POST', 'a=1', handler: $handler);

        $this->assertSame([
            'a' => '1',
        ], $handler->post);
        $this->assertSame([
            'a' => '1',
            'added' => 'by handler',
        ], $received['post']);
        $this->assertSame('a=1', $received['input']);
    }

    public function testGlobalsHandlerCanEmptyTheForm(): void
    {
        $handler = new class() implements GlobalsHandler {
            public function handle(array &$globals): void
            {
                $globals['_POST'] = [];
            }
        };

        $this->assertSame([], $this->send('POST', 'a=1', handler: $handler)['post']);
    }

    /**
     * @param array<string, string> $headers
     * @return array{post: array<mixed>, request: array<mixed>, input: string}
     */
    private function send(
        string $method,
        string $body,
        array $headers = [
            'Content-Type' => self::FORM,
        ],
        string $iniOptions = '',
        ?GlobalsHandler $handler = null,
    ): array {
        $response = (new Client($this->testDocumentRoot, 'index.php', $handler, $this->phpWithIni($iniOptions)))
            ->request($method, 'http://localhost/?from_get=1', RequestOptions::create()->headers($headers)->body($body)->build());

        /** @var array{post: array<mixed>, request: array<mixed>, input: string} */
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
