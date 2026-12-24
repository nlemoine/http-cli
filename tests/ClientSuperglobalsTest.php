<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Server\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PHP fills the superglobals from the request, as its ini says.
 */
final class ClientSuperglobalsTest extends AbstractHttpCliTestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function variablesOrderProvider(): iterable
    {
        yield 'with the environment' => ['EGPCS', 'test'];
        // The value of the php.ini files that come with PHP
        yield 'without the environment' => ['GPCS', null];
    }

    #[DataProvider('variablesOrderProvider')]
    public function testEnvFollowsTheIni(string $variablesOrder, ?string $expected): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_ENV["APP_ENV"] ?? null, getenv("APP_ENV")]);');
        $server = new BuiltInServer(phpOptions: ['-d', 'variables_order=' . $variablesOrder], env: [
            'APP_ENV' => 'test',
        ]);

        $response = (new Client($this->testDocumentRoot, server: $server))->request('GET', 'http://localhost/');

        $this->assertSame([$expected, 'test'], json_decode($response->getContent(), true));
    }

    /**
     * @return iterable<string, array{list<string>, array<string, string>}>
     */
    public static function requestOrderProvider(): iterable
    {
        yield 'GP' => [['-d', 'request_order=GP'], [
            'key' => 'post',
            'from_get' => '1',
        ]];
        yield 'GPC' => [['-d', 'request_order=GPC'], [
            'key' => 'cookie',
            'from_get' => '1',
        ]];
        yield 'empty' => [['-d', 'request_order='], []];
    }

    /**
     * @param list<string> $phpOptions
     * @param array<string, string> $expected
     */
    #[DataProvider('requestOrderProvider')]
    public function testRequestFollowsTheIni(array $phpOptions, array $expected): void
    {
        $this->createTestFile('index', '<?php echo json_encode($_REQUEST);');

        $response = (new Client($this->testDocumentRoot, server: new BuiltInServer(phpOptions: $phpOptions)))->request(
            'POST',
            'http://localhost/?key=get&from_get=1',
            RequestOptions::create()
                ->formParams([
                    'key' => 'post',
                ])
                ->cookies([
                    'key' => 'cookie',
                ])
                ->build()
        );

        $this->assertSame($expected, json_decode($response->getContent(), true));
    }

    /**
     * Libraries read HTTP_PROXY as the proxy of the machine: a header must not be able to set it.
     */
    #[DataProvider('httpProxyProvider')]
    public function testHttpProxyIsNeverTheOneOfAHeader(?string $configured): void
    {
        $this->createTestFile('index', '<?php echo json_encode([$_SERVER["HTTP_PROXY"] ?? null, getenv("HTTP_PROXY"), $_SERVER["HTTP_PROXY_AUTHORIZATION"]]);');
        $client = new Client(
            $this->testDocumentRoot,
            serverParams: $configured === null ? [] : [
                'HTTP_PROXY' => $configured,
            ],
            server: new BuiltInServer(env: [
                'HTTP_PROXY' => $configured ?? false,
            ]),
        );

        $response = $client->request('GET', 'http://localhost/', RequestOptions::create()
            ->header('Proxy', 'http://header.example:3128')
            ->header('Proxy-Authorization', 'Basic abc')
            ->build());

        $this->assertSame([$configured, $configured ?? false, 'Basic abc'], json_decode($response->getContent(), true));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function httpProxyProvider(): iterable
    {
        yield 'no proxy' => [null];
        yield 'proxy of the machine' => ['http://machine.example:3128'];
    }
}
