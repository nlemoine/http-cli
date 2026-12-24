<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Nothing from the request that the calling process is itself handling may reach the executed script.
 */
final class ClientRequestIsolationTest extends AbstractHttpCliTestCase
{
    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function requestProvider(): iterable
    {
        yield 'GET without body' => ['GET', []];
        yield 'POST with form parameters' => ['POST', [
            'field' => 'value',
        ]];
    }

    /**
     * @param array<string, string> $formParams
     */
    #[DataProvider('requestProvider')]
    public function testARequestMadeByAScriptThatHandlesOne(string $method, array $formParams): void
    {
        $this->createTestFile('script', '<?php echo json_encode([
            "input" => file_get_contents("php://input"),
            "get" => $_GET,
            "post" => $_POST,
            "cookie" => $_COOKIE,
            "server" => array_values(array_intersect(array_keys($_SERVER), ["HTTP_AUTHORIZATION", "HTTP_COOKIE", "PHP_AUTH_USER", "PHP_AUTH_PW", "HTTPS", "HTTP_X_CALLER"])),
            "env" => $_ENV["HTTP_X_CALLER"] ?? getenv("HTTP_X_CALLER"),
        ]);');
        $this->createTestFile('caller', sprintf(
            '<?php require %s; echo (new n5s\HttpCli\Client(__DIR__))->request(%s, "http://localhost/script.php", new n5s\HttpCli\Request\RequestOptions(formParams: %s))->getContent();',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($method, true),
            var_export($formParams, true),
        ));

        $client = new Client($this->testDocumentRoot, server: new BuiltInServer(phpOptions: ['-d', 'variables_order=EGPCS']));
        $response = $client->request('POST', 'https://localhost/caller.php?caller=1', new RequestOptions(
            headers: [
                'X-Caller' => '1',
            ],
            formParams: [
                'caller' => '1',
            ],
            basicAuth: ['caller', 'secret'],
            cookies: [
                'caller' => '1',
            ],
        ));

        $this->assertSame([
            'input' => http_build_query($formParams),
            'get' => [],
            'post' => $formParams,
            'cookie' => [],
            'server' => [],
            'env' => false,
        ], json_decode($response->getContent(), true), $response->getErrorOutput());
    }
}
