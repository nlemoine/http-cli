<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Request;

use InvalidArgumentException;
use JsonException;
use n5s\HttpCli\Request\Request;
use n5s\HttpCli\Request\RequestFactory;
use n5s\HttpCli\Request\RequestOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Each test asserts the whole list of headers: nothing may appear that no option asked for.
 */
final class RequestFactoryTest extends TestCase
{
    private const array FORM = ['Content-Type', 'application/x-www-form-urlencoded'];

    private const array JSON = ['Content-Type', 'application/json'];

    #[DataProvider('methodsProvider')]
    public function testNothingIsAddedToARequestWithoutOptions(string $method): void
    {
        $this->assertRequest(
            [$method, 'http://example.com/a?b=1&b=2#c', [], ''],
            RequestFactory::fromOptions($method, 'http://example.com/a?b=1&b=2#c', new RequestOptions())
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodsProvider(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'POST has no content type without a body' => ['POST'];
    }

    public function testTimeoutAndSessionAreNotPartOfTheRequest(): void
    {
        $this->assertRequest(['GET', '/', [], ''], RequestFactory::fromOptions('GET', '/', new RequestOptions(
            timeout: 3.0,
            session: [
                'a' => 1,
            ],
        )));
    }

    public function testHeadersBecomeLinesInOrder(): void
    {
        $request = RequestFactory::fromOptions('GET', '/', new RequestOptions(headers: [
            'X-B' => '1',
            'x-a' => ' 2 ',
            'X-Multi' => ['a', 'b'],
            'X-None' => [],
            '123' => 4,
            'x-b' => '5',
        ]));

        $this->assertSame([
            ['X-B', '1'],
            ['x-a', '2'],
            ['X-Multi', 'a'],
            ['X-Multi', 'b'],
            ['123', '4'],
            ['x-b', '5'],
        ], $request->headers);
    }

    public function testTheMethodIsInUppercase(): void
    {
        $this->assertSame('POST', RequestFactory::fromOptions('post', '/', new RequestOptions())->method);
    }

    public function testAHeaderValueCanBeAStringable(): void
    {
        $value = new class() {
            public string $property = 'property';

            public function __toString(): string
            {
                return 'string';
            }
        };

        $request = RequestFactory::fromOptions('GET', '/', new RequestOptions(headers: [
            'X-A' => $value,
        ]));

        $this->assertSame([['X-A', 'string']], $request->headers);
    }

    public function testAHeaderCannotAddAnother(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RequestFactory::fromOptions('GET', '/', new RequestOptions(headers: [
            'X-A' => "1\r\nX-B: 2",
        ]));
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('queriesProvider')]
    public function testTheQueryIsAppendedToTheUrl(string $url, array $query, string $expected): void
    {
        $this->assertRequest(['GET', $expected, [], ''], RequestFactory::fromOptions('GET', $url, new RequestOptions(query: $query)));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function queriesProvider(): iterable
    {
        $one = [
            'a' => '1',
        ];

        yield 'no query in the URL' => ['http://h/p', $one, 'http://h/p?a=1'];
        yield 'no path in the URL' => ['http://h', $one, 'http://h?a=1'];
        yield 'repeated parameter in the URL' => ['/p?z=1&b=%20&b=+&a=0', $one, '/p?z=1&b=%20&b=+&a=0&a=1'];
        // PHP merges the values of an array
        yield 'array in the URL and in the option' => ['/p?a[]=1&a[]=2', [
            'a' => ['3'],
        ], '/p?a[]=1&a[]=2&a%5B0%5D=3'];
        yield 'empty query in the URL' => ['/p?', $one, '/p?a=1'];
        yield 'query that ends with a question mark' => ['/p?b?', $one, '/p?b?&a=1'];
        yield 'fragment' => ['/p#f?g', $one, '/p?a=1'];
        yield 'values to encode' => [
            '/p',
            [
                'a b' => 'x y&+é',
                'n' => [
                    'k' => ['1', '2'],
                ],
                'f' => false,
            ],
            '/p?a%20b=x%20y%26%2B%C3%A9&n%5Bk%5D%5B0%5D=1&n%5Bk%5D%5B1%5D=2&f=0',
        ];
        yield 'nothing left once encoded' => [
            '/p#f',
            [
                'a' => null,
                'b' => [],
            ],
            '/p#f',
        ];
    }

    /**
     * @param array{string, string}|null $contentType
     */
    #[DataProvider('bodiesProvider')]
    public function testTheBodyIsEncoded(RequestOptions $options, ?array $contentType, string $body): void
    {
        // The method changes nothing: PHP is the one that reads a form only from a POST
        foreach (['POST', 'PUT', 'GET'] as $method) {
            $this->assertRequest(
                [$method, '/', $contentType === null ? [] : [$contentType], $body],
                RequestFactory::fromOptions($method, '/', $options)
            );
        }
    }

    /**
     * @return iterable<string, array{RequestOptions, array{string, string}|null, string}>
     */
    public static function bodiesProvider(): iterable
    {
        yield 'raw body' => [new RequestOptions(body: "a=1\0\xff"), null, "a=1\0\xff"];
        yield 'raw body that is falsy' => [new RequestOptions(body: '0'), null, '0'];
        yield 'JSON array' => [new RequestOptions(json: [
            'a' => [1, 'é/'],
        ]), self::JSON, '{"a":[1,"\u00e9\/"]}'];
        yield 'JSON empty object' => [new RequestOptions(json: new stdClass()), self::JSON, '{}'];
        yield 'JSON nested empty object' => [new RequestOptions(json: [
            'o' => new stdClass(),
        ]), self::JSON, '{"o":{}}'];
        yield 'JSON empty array' => [new RequestOptions(json: []), self::JSON, '[]'];
        yield 'JSON false' => [new RequestOptions(json: false), self::JSON, 'false'];
        yield 'form' => [
            new RequestOptions(formParams: [
                'a b' => 'x y&+é',
                'n' => [
                    'k' => ['1', '2'],
                ],
                't' => true,
            ]),
            self::FORM,
            'a+b=x+y%26%2B%C3%A9&n%5Bk%5D%5B0%5D=1&n%5Bk%5D%5B1%5D=2&t=1',
        ];
        yield 'empty form' => [new RequestOptions(formParams: []), null, ''];
        yield 'empty multipart' => [new RequestOptions(multipart: []), null, ''];
    }

    /**
     * As the HTTP client of Symfony does, and as PHP does with an enum since 8.4
     */
    #[DataProvider('objectsProvider')]
    public function testObjectsAreEncodedInTheQueryAndInAForm(mixed $value, string $expected): void
    {
        $params = [
            'v' => $value,
            'n' => [
                'k' => [$value],
            ],
            'last' => '1',
        ];
        $expected = sprintf($expected, 'v') . sprintf($expected, 'n[k][0]') . 'last=1';

        $this->assertSame('/?' . $expected, rawurldecode(RequestFactory::fromOptions('GET', '/', new RequestOptions(query: $params))->url));
        $this->assertSame($expected, urldecode((string) RequestFactory::fromOptions('POST', '/', new RequestOptions(formParams: $params))->body));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function objectsProvider(): iterable
    {
        $uid = new class('42') {
            public function __construct(
                protected string $uid,
            ) {
            }

            public function __toString(): string
            {
                return $this->uid;
            }
        };
        $page = new class($uid) {
            public string $sort = 'asc';

            private string $hidden = 'x';

            public function __construct(
                public object $after,
            ) {
            }

            public function __toString(): string
            {
                return 'page' . $this->hidden;
            }
        };

        yield 'object that has a string value' => [$uid, '%s=42&'];
        yield 'enum' => [Suit::Hearts, '%s=H&'];
        yield 'object with public properties' => [$page, '%1$s[sort]=asc&%1$s[after]=42&'];
        yield 'object without anything to encode' => [new stdClass(), ''];
    }

    public function testAValueThatJsonCanNotEncodeIsRefused(): void
    {
        try {
            RequestFactory::fromOptions('POST', '/', new RequestOptions(json: "\xff"));
            $this->fail('The value was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The value of "json" can not be encoded: Malformed UTF-8 characters, possibly incorrectly encoded', $e->getMessage());
            $this->assertInstanceOf(JsonException::class, $e->getPrevious());
        }
    }

    public function testMultipartIsSentAsAStream(): void
    {
        $request = RequestFactory::fromOptions('POST', '/', new RequestOptions(multipart: [[
            'name' => 'a',
            'contents' => '1',
        ]]));

        $this->assertCount(1, $request->headers);
        $this->assertSame('Content-Type', $request->headers[0][0]);
        $this->assertSame(1, preg_match('#^multipart/form-data; boundary=(\w+)$#', $request->headers[0][1], $matches));
        $this->assertSame(
            "--{$matches[1]}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--{$matches[1]}--\r\n",
            stream_get_contents($request->body)
        );
    }

    #[DataProvider('multipartTypesProvider')]
    public function testMultipartTypeOfTheCallerGetsTheBoundary(string $type): void
    {
        $request = RequestFactory::fromOptions('POST', '/', new RequestOptions(headers: [
            'content-type' => $type,
        ], multipart: [[
            'name' => 'a',
            'contents' => '1',
        ]]));

        $this->assertCount(1, $request->headers);
        $this->assertSame(1, preg_match('#^multipart/form-data; boundary=(\w+)$#', $request->headers[0][1], $matches));
        $this->assertStringStartsWith("--{$matches[1]}\r\n", (string) stream_get_contents($request->body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function multipartTypesProvider(): iterable
    {
        yield 'no boundary' => ['multipart/form-data'];
        yield 'other case' => ['Multipart/Form-Data'];
        yield 'boundary that is not the one of the body' => ['multipart/form-data; boundary=x'];
    }

    #[DataProvider('authorizationsProvider')]
    public function testAuthorization(string $url, RequestOptions $options, string $expected): void
    {
        $this->assertRequest(['GET', $url, [['Authorization', $expected]], ''], RequestFactory::fromOptions('GET', $url, $options));
    }

    /**
     * @return iterable<string, array{string, RequestOptions, string}>
     */
    public static function authorizationsProvider(): iterable
    {
        yield 'basic' => ['/', new RequestOptions(basicAuth: ['user', 'pa:ss:']), 'Basic ' . base64_encode('user:pa:ss:')];
        yield 'bearer' => ['/', new RequestOptions(bearerToken: 'abc.def'), 'Bearer abc.def'];
        yield 'user and password in the URL' => ['http://us%40er:p%C3%A9:s@h/', new RequestOptions(), 'Basic ' . base64_encode('us@er:pé:s')];
        yield 'user only in the URL' => ['http://user@h/', new RequestOptions(), 'Basic ' . base64_encode('user:')];
        yield 'an option wins over the URL' => ['http://user@h/', new RequestOptions(bearerToken: 'abc'), 'Bearer abc'];
    }

    public function testUserAgent(): void
    {
        $this->assertRequest(
            ['GET', '/', [['User-Agent', 'ua/1']], ''],
            RequestFactory::fromOptions('GET', '/', new RequestOptions(userAgent: 'ua/1'))
        );
    }

    #[DataProvider('optionsWithADefaultHeaderProvider')]
    public function testAHeaderOfTheCallerIsNeverReplacedNorDoubled(string $name, RequestOptions $options, string $url = '/'): void
    {
        $this->assertSame([[$name, 'mine']], RequestFactory::fromOptions('POST', $url, $options)->headers);
    }

    /**
     * @return iterable<string, array{0: string, 1: RequestOptions, 2?: string}>
     */
    public static function optionsWithADefaultHeaderProvider(): iterable
    {
        $type = [
            'content-type' => 'mine',
        ];
        $authorization = [
            'authorization' => 'mine',
        ];

        yield 'json' => ['content-type', new RequestOptions(headers: $type, json: [])];
        yield 'form' => ['content-type', new RequestOptions(headers: $type, formParams: [
            'a' => '1',
        ])];
        yield 'multipart' => ['content-type', new RequestOptions(headers: $type, multipart: [[
            'name' => 'a',
            'contents' => '1',
        ]])];
        yield 'basic' => ['authorization', new RequestOptions(headers: $authorization, basicAuth: ['u', 'p'])];
        yield 'bearer' => ['authorization', new RequestOptions(headers: $authorization, bearerToken: 't')];
        yield 'user in the URL' => ['authorization', new RequestOptions(headers: $authorization), 'http://u:p@h/'];
        yield 'user agent' => ['USER-AGENT', new RequestOptions(headers: [
            'USER-AGENT' => 'mine',
        ], userAgent: 'ua/1')];
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $cookies
     * @param list<array{string, string}> $expected
     */
    #[DataProvider('cookiesProvider')]
    public function testCookies(array $headers, array $cookies, array $expected): void
    {
        $request = RequestFactory::fromOptions('GET', '/', new RequestOptions(headers: $headers, cookies: $cookies));

        $this->assertSame($expected, $request->headers);
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, array<string, mixed>, list<array{string, string}>}>
     */
    public static function cookiesProvider(): iterable
    {
        $cookies = [
            'a' => 'x y|z;+%',
            'b' => '',
        ];

        yield 'values are encoded' => [[], $cookies, [['Cookie', 'a=x%20y%7Cz%3B%2B%25; b=']]];
        yield 'arrays' => [[], [
            'k' => [
                'a' => '1',
                'b' => ['2', '3'],
            ],
            'l' => '4',
        ], [['Cookie', 'k[a]=1; k[b][0]=2; k[b][1]=3; l=4']]];
        yield 'percent sign in a name' => [[], [
            '%s' => [
                '%d' => ['1'],
            ],
        ], [['Cookie', '%s[%d][0]=1']]];
        yield 'before the header of the caller' => [
            [
                'cookie' => 'c=%20',
                'X-A' => '1',
            ],
            $cookies,
            [['X-A', '1'], ['Cookie', 'a=x%20y%7Cz%3B%2B%25; b=; c=%20']],
        ];
        yield 'before several headers of the caller' => [
            [
                'Cookie' => ['c=1', 'd=2'],
            ],
            [
                'a' => '1',
            ],
            [['Cookie', 'a=1; c=1; d=2']],
        ];
        yield 'name made of digits' => [[], [
            '123' => '1',
        ], [['Cookie', '123=1']]];
        yield 'without a value' => [[], [
            'a' => null,
            'b' => [
                'c' => null,
                'd' => '1',
            ],
            'k' => [],
        ], [['Cookie', 'b[d]=1']]];
        yield 'only an empty array' => [[], [
            'k' => [],
        ], []];
        yield 'none, but headers of the caller' => [
            [
                'cookie' => ['c=1', 'd=2'],
            ],
            [],
            [['Cookie', 'c=1; d=2']],
        ];
    }

    /**
     * @param array<string, mixed> $cookies
     */
    #[DataProvider('invalidCookieNamesProvider')]
    public function testACookieNameCannotAddAnotherCookie(array $cookies): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cookie name');

        RequestFactory::fromOptions('GET', '/', new RequestOptions(cookies: $cookies));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCookieNamesProvider(): iterable
    {
        yield 'semicolon' => [[
            'a;b' => '1',
        ]];
        yield 'equals sign' => [[
            'a=b' => '1',
        ]];
        yield 'in a nested name' => [[
            'a' => [
                'b;c' => '1',
            ],
        ]];
    }

    public function testEveryOptionAtOnce(): void
    {
        $request = RequestFactory::fromOptions('POST', 'http://h/p?z=1', new RequestOptions(
            headers: [
                'X-A' => '1',
            ],
            query: [
                'q' => '2',
            ],
            formParams: [
                'f' => '3',
            ],
            bearerToken: 't',
            userAgent: 'ua',
            cookies: [
                'c' => '4',
            ],
        ));

        $this->assertRequest(['POST', 'http://h/p?z=1&q=2', [
            ['X-A', '1'],
            self::FORM,
            ['Authorization', 'Bearer t'],
            ['User-Agent', 'ua'],
            ['Cookie', 'c=4'],
        ], 'f=3'], $request);
    }

    /**
     * @param array{string, string, list<array{string, string}>, string} $expected
     */
    private function assertRequest(array $expected, Request $request): void
    {
        $this->assertSame($expected, [$request->method, $request->url, $request->headers, $request->body]);
    }
}
