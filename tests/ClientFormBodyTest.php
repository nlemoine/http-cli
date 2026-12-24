<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A form given as a raw body. How PHP reads it is checked with the other requests, in Server/.
 */
final class ClientFormBodyTest extends AbstractHttpCliTestCase
{
    private const string FORM = 'application/x-www-form-urlencoded';

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function requestProvider(): iterable
    {
        $form = [
            'a' => '1',
        ];

        yield 'form' => ['POST', [
            'Content-Type' => self::FORM,
        ], $form];
        yield 'lowercase' => ['post', [
            'content-type' => self::FORM,
        ], $form];
        yield 'other method' => ['PUT', [
            'Content-Type' => self::FORM,
        ], []];
        yield 'other type' => ['POST', [
            'Content-Type' => 'application/json',
        ], []];
        yield 'no type' => ['POST', [], []];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $post
     */
    #[DataProvider('requestProvider')]
    public function testOnlyThePostOfAFormFillsPost(string $method, array $headers, array $post): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_POST, $_REQUEST, file_get_contents("php://input")]);');

        $client = new Client($this->testDocumentRoot, server: new BuiltInServer(phpOptions: ['-d', 'request_order=GP']));
        $response = $client->request($method, 'http://localhost/?b=2', RequestOptions::create()->headers($headers)->body('a=1')->build());

        $this->assertSame([
            $post,
            [
                'b' => '2',
                ...$post,
            ],
            'a=1',
        ], json_decode($response->getContent(), true));
    }

    /**
     * The warning of PHP comes before the script, and must not prevent it from starting its session.
     */
    public function testAFormAboveMaxInputVarsLeavesTheSession(): void
    {
        $this->createTestFile('index', '<?php $isStarted = session_start(); $_SESSION["n"]++; echo json_encode([$isStarted, count($_POST) >= 5 && count($_POST) < 7]);');

        $response = (new Client($this->testDocumentRoot, server: new BuiltInServer(phpOptions: ['-d', 'max_input_vars=5'])))->request(
            'POST',
            'http://localhost/',
            RequestOptions::create()
                ->header('Content-Type', self::FORM)
                ->body('a=1&b=1&c=1&d=1&e=1&f=1&g=1')
                ->session([
                    'n' => 41,
                ])
                ->build()
        );

        $this->assertSame('[true,true]', $response->getContent());
        $this->assertSame([
            'n' => 42,
        ], $response->getSession());
    }
}
