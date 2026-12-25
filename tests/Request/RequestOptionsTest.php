<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Request;

use InvalidArgumentException;
use n5s\HttpCli\Request\RequestOptions;
use n5s\HttpCli\Request\RequestOptionsBuilder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class RequestOptionsTest extends TestCase
{
    // Factory Methods
    public function testCreateReturnsBuilder(): void
    {
        $builder = RequestOptions::create();

        $this->assertInstanceOf(RequestOptionsBuilder::class, $builder);
    }

    public function testEmptyReturnsDefaultOptions(): void
    {
        $options = RequestOptions::empty();

        $this->assertInstanceOf(RequestOptions::class, $options);
        $this->assertNull($options->timeout);
        $this->assertEmpty($options->headers);
        $this->assertEmpty($options->query);
        $this->assertNull($options->body);
        $this->assertNull($options->json);
        $this->assertEmpty($options->formParams);
        $this->assertEmpty($options->multipart);
        $this->assertNull($options->basicAuth);
        $this->assertNull($options->bearerToken);
        $this->assertNull($options->userAgent);
        $this->assertEmpty($options->cookies);
        $this->assertNull($options->session);
    }

    // Constructor
    public function testConstructorWithAllParameters(): void
    {
        $options = new RequestOptions(
            timeout: 30.0,
            headers: [
                'Content-Type' => 'application/json',
            ],
            query: [
                'page' => 1,
            ],
            body: 'raw body',
            json: null,
            formParams: [],
            multipart: [],
            bearerToken: 'token123',
            userAgent: 'TestAgent/1.0',
            cookies: [
                'session' => 'abc123',
            ],
            session: [
                'user_id' => 42,
            ],
        );

        $this->assertEquals(30.0, $options->timeout);
        $this->assertEquals([
            'Content-Type' => 'application/json',
        ], $options->headers);
        $this->assertEquals([
            'page' => 1,
        ], $options->query);
        $this->assertEquals('raw body', $options->body);
        $this->assertNull($options->basicAuth);
        $this->assertEquals('token123', $options->bearerToken);
        $this->assertEquals('TestAgent/1.0', $options->userAgent);
        $this->assertEquals([
            'session' => 'abc123',
        ], $options->cookies);
        $this->assertEquals([
            'user_id' => 42,
        ], $options->session);
    }

    // Validation: Timeout
    public function testAZeroTimeoutIsNoLimit(): void
    {
        $this->assertSame(0.0, (new RequestOptions(timeout: 0))->timeout);
    }

    #[TestWith([-1.0])]
    #[TestWith([INF])]
    #[TestWith([NAN])]
    public function testRefusesAnInvalidTimeout(float $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The timeout must be a positive number of seconds');

        new RequestOptions(timeout: $timeout);
    }

    public function testValidationAcceptsPositiveTimeout(): void
    {
        $options = new RequestOptions(timeout: 0.001);

        $this->assertEquals(0.001, $options->timeout);
    }

    // Validation: Body Options
    public function testValidationRejectsMultipleBodyOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one body option');

        new RequestOptions(body: 'raw', json: [
            'key' => 'value',
        ]);
    }

    public function testValidationRejectsBodyAndFormParams(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one body option');

        new RequestOptions(body: 'raw', formParams: [
            'key' => 'value',
        ]);
    }

    public function testValidationRejectsJsonAndFormParams(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one body option');

        new RequestOptions(json: [
            'a' => 1,
        ], formParams: [
            'b' => 2,
        ]);
    }

    public function testValidationRejectsBodyAndMultipart(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one body option');

        new RequestOptions(
            body: 'raw',
            multipart: [[
                'name' => 'file',
                'contents' => 'data',
            ]]
        );
    }

    public function testValidationRejectsThreeBodyOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one body option');

        new RequestOptions(
            body: 'raw',
            json: [
                'a' => 1,
            ],
            formParams: [
                'b' => 2,
            ]
        );
    }

    public function testValidationAcceptsSingleBodyOption(): void
    {
        $options1 = new RequestOptions(body: 'raw');
        $this->assertEquals('raw', $options1->body);

        $options2 = new RequestOptions(json: [
            'key' => 'value',
        ]);
        $this->assertEquals([
            'key' => 'value',
        ], $options2->json);

        $options3 = new RequestOptions(formParams: [
            'key' => 'value',
        ]);
        $this->assertEquals([
            'key' => 'value',
        ], $options3->formParams);

        $options4 = new RequestOptions(multipart: [[
            'name' => 'file',
            'contents' => 'data',
        ]]);
        $this->assertCount(1, $options4->multipart);
    }

    // Type Enforcement (via PHPDoc)
    // Headers are typed as array<string, string>, so keys are always strings
    // Runtime validation was removed as it's now handled by static analysis

    public function testValidationRejectsTwoWaysToAuthenticate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one of basicAuth and bearerToken can be specified');

        new RequestOptions(basicAuth: ['user', 'pass'], bearerToken: 'token');
    }

    /**
     * @param array<mixed> $basicAuth
     */
    #[TestWith([['user']])]
    #[TestWith([['user', 5]])]
    #[TestWith([['user', 'pass', 'digest']])]
    #[TestWith([[
        'username' => 'user',
        'password' => 'pass',
    ]])]
    public function testValidationRejectsABasicAuthThatIsNotTwoStrings(array $basicAuth): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('basicAuth must be a list of two strings, the username and the password');

        // @phpstan-ignore argument.type (the type is not checked at runtime)
        new RequestOptions(basicAuth: $basicAuth);
    }

    public function testValidationAcceptsValidBasicAuth(): void
    {
        $options = new RequestOptions(basicAuth: ['username', 'password']);

        $this->assertEquals(['username', 'password'], $options->basicAuth);
    }

    public function testValidationAcceptsStringHeaderNames(): void
    {
        $options = new RequestOptions(headers: [
            'X-Custom' => 'value',
            'Accept' => 'application/json',
        ]);

        $this->assertEquals([
            'X-Custom' => 'value',
            'Accept' => 'application/json',
        ], $options->headers);
    }

    // Immutability
    public function testOptionsAreImmutable(): void
    {
        $options = new RequestOptions(
            timeout: 30.0,
            headers: [
                'X-Test' => 'value',
            ]
        );

        // Properties are readonly, this test verifies they exist and have expected values
        $this->assertEquals(30.0, $options->timeout);
        $this->assertEquals([
            'X-Test' => 'value',
        ], $options->headers);
    }
}
