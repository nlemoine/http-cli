<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Request;

use GuzzleHttp\Psr7\MimeType;
use InvalidArgumentException;
use n5s\HttpCli\Request\MultipartEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MultipartEncoderTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $parts
     * @param list<string> $expected What is between the boundaries
     */
    #[DataProvider('partsProvider')]
    public function testEncode(array $parts, array $expected): void
    {
        [$body, $contentType] = MultipartEncoder::encode($parts);

        $this->assertSame(1, preg_match('#^multipart/form-data; boundary=([0-9a-f]{32})$#', $contentType, $matches));

        $separator = '--' . $matches[1];
        $bytes = '';

        foreach ($expected as $part) {
            $bytes .= $separator . "\r\n" . $part . "\r\n";
        }

        $this->assertSame($bytes . $separator . "--\r\n", stream_get_contents($body));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, list<string>}>
     */
    public static function partsProvider(): iterable
    {
        $image = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\1\0\0\0\1\10\2\0\0\0";

        yield 'fields, with the names PHP turns into arrays' => [
            [
                [
                    'name' => 'tags[]',
                    'contents' => 'x',
                ],
                [
                    'name' => 'tags[]',
                    'contents' => "y\r\n",
                ],
                [
                    'name' => 'u[name]',
                    'contents' => '',
                ],
            ],
            [
                "Content-Disposition: form-data; name=\"tags[]\"\r\n\r\nx",
                "Content-Disposition: form-data; name=\"tags[]\"\r\n\r\ny\r\n",
                "Content-Disposition: form-data; name=\"u[name]\"\r\n\r\n",
            ],
        ];
        yield 'file whose type comes from its name, not from its contents' => [
            [[
                'name' => 'f',
                'contents' => $image,
                'filename' => 'dir.png/a.b.TXT',
            ]],
            ["Content-Disposition: form-data; name=\"f\"; filename=\"dir.png/a.b.TXT\"\r\nContent-Type: text/plain\r\n\r\n" . $image],
        ];
        yield 'file with an unknown extension' => [
            [[
                'name' => 'f',
                'contents' => $image,
                'filename' => 'a.unknown',
            ]],
            ["Content-Disposition: form-data; name=\"f\"; filename=\"a.unknown\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $image],
        ];
        yield 'file without an extension' => [
            [[
                'name' => 'f',
                'contents' => 'text',
                'filename' => 'png',
            ]],
            ["Content-Disposition: form-data; name=\"f\"; filename=\"png\"\r\nContent-Type: application/octet-stream\r\n\r\ntext"],
        ];
        yield 'file without a name' => [
            [[
                'name' => 'f',
                'contents' => 'text',
                'filename' => '',
            ]],
            ["Content-Disposition: form-data; name=\"f\"; filename=\"\"\r\nContent-Type: application/octet-stream\r\n\r\ntext"],
        ];
        yield 'empty file' => [
            [[
                'name' => 'f',
                'contents' => '',
                'filename' => 'a.txt',
            ]],
            ["Content-Disposition: form-data; name=\"f\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\n"],
        ];
        yield 'type given, whatever its case, and other headers' => [
            [[
                'name' => 'f',
                'contents' => 'text',
                'filename' => 'a.txt',
                'headers' => [
                    'content-TYPE' => ' text/x-mine ',
                    'X-Extra' => '1',
                ],
            ]],
            ["Content-Disposition: form-data; name=\"f\"; filename=\"a.txt\"\r\ncontent-TYPE: text/x-mine\r\nX-Extra: 1\r\n\r\ntext"],
        ];
        yield 'type given for a field' => [
            [[
                'name' => 'f',
                'contents' => '{}',
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
            ]],
            ["Content-Disposition: form-data; name=\"f\"\r\nContent-Type: application/json\r\n\r\n{}"],
        ];
        yield 'disposition given' => [
            [[
                'name' => 'f',
                'contents' => 'text',
                'headers' => [
                    'content-disposition' => 'form-data; name="other"',
                    '123' => '4',
                ],
            ]],
            ["content-disposition: form-data; name=\"other\"\r\n123: 4\r\n\r\ntext"],
        ];
        yield 'names that would end the line or the quotes' => [
            [[
                'name' => "a\"b\r\nX: 1",
                'contents' => 'text',
                'filename' => "c\"d\r\n\r\ne\\f%22é.txt",
            ]],
            [
                'Content-Disposition: form-data; name="a%22b%0D%0AX: 1"; filename="c%22d%0D%0A%0D%0Ae\f%22é.txt"'
                . "\r\nContent-Type: text/plain\r\n\r\ntext",
            ],
        ];
    }

    #[TestWith(['aac'])]
    #[TestWith(['avi'])]
    #[TestWith(['css'])]
    #[TestWith(['csv'])]
    #[TestWith(['docx'])]
    #[TestWith(['epub'])]
    #[TestWith(['flac'])]
    #[TestWith(['gif'])]
    #[TestWith(['gz'])]
    #[TestWith(['heic'])]
    #[TestWith(['heif'])]
    #[TestWith(['html'])]
    #[TestWith(['jpeg'])]
    #[TestWith(['jpg'])]
    #[TestWith(['js'])]
    #[TestWith(['json'])]
    #[TestWith(['m4v'])]
    #[TestWith(['mkv'])]
    #[TestWith(['mov'])]
    #[TestWith(['mp3'])]
    #[TestWith(['mp4'])]
    #[TestWith(['mpeg'])]
    #[TestWith(['mpg'])]
    #[TestWith(['ods'])]
    #[TestWith(['odt'])]
    #[TestWith(['pdf'])]
    #[TestWith(['png'])]
    #[TestWith(['pptx'])]
    #[TestWith(['svg'])]
    #[TestWith(['txt'])]
    #[TestWith(['webp'])]
    #[TestWith(['xls'])]
    #[TestWith(['xlsx'])]
    #[TestWith(['xml'])]
    #[TestWith(['zip'])]
    public function testTheTypeOfAFileIsTheOneThatGuzzleSends(string $extension): void
    {
        [$body] = MultipartEncoder::encode([[
            'name' => 'f',
            'contents' => 'contents',
            'filename' => 'a.' . $extension,
        ]]);

        $this->assertStringContainsString("\r\nContent-Type: " . MimeType::fromExtension($extension) . "\r\n\r\ncontents", (string) stream_get_contents($body));
    }

    public function testThePartsCanHaveKeys(): void
    {
        // @phpstan-ignore argument.type (the type is not checked at runtime)
        [$body] = MultipartEncoder::encode([
            'file' => [
                'name' => 'a',
                'contents' => '1',
            ],
        ]);

        $this->assertStringContainsString("name=\"a\"\r\n\r\n1\r\n", (string) stream_get_contents($body));
    }

    public function testEachBodyHasItsOwnBoundary(): void
    {
        $this->assertNotSame(MultipartEncoder::encode([])[1], MultipartEncoder::encode([])[1]);
    }

    public function testABodyThatCannotBeWrittenIsNotTruncated(): void
    {
        // The directory of the temporary files can only be changed when PHP starts
        $script = <<<'PHP'
            require $argv[1];

            try {
                n5s\HttpCli\Request\MultipartEncoder::encode([['name' => 'f', 'contents' => str_repeat('a', 3_000_000)]]);
            } catch (RuntimeException $e) {
                echo $e->getMessage();
            }
            PHP;

        $process = new Process([
            PHP_BINARY,
            '-d', 'display_errors=0',
            '-d', 'sys_temp_dir=' . __FILE__,
            '-r', $script,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
        ]);
        $process->mustRun();

        $this->assertSame('Failed to write the multipart body to its temporary stream', $process->getOutput());
    }

    #[DataProvider('unreadableNamesProvider')]
    public function testANameThatPhpCannotReadBackIsRefused(string $name): void
    {
        foreach ([[$name, 'a.txt'], ['f', $name]] as [$partName, $filename]) {
            try {
                MultipartEncoder::encode([[
                    'name' => $partName,
                    'contents' => '1',
                    'filename' => $filename,
                ]]);
                $this->fail('The name was accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('backslash', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableNamesProvider(): iterable
    {
        yield 'a backslash at the end escapes the quote' => ['a\\'];
        yield 'a NUL character ends the name' => ["a\0b"];
    }

    #[DataProvider('invalidPartsProvider')]
    public function testRefusesAPartThatCanNotBeSent(mixed $part, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // @phpstan-ignore argument.type (the type is not checked at runtime)
        MultipartEncoder::encode([[
            'name' => 'a',
            'contents' => '1',
        ], $part]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidPartsProvider(): iterable
    {
        yield 'a value, as in formParams' => ['1', 'The part 1 must be an array, string given.'];
        yield 'no name' => [[
            'contents' => '1',
        ], 'The "name" of the part 1 must be a string, null given.'];
        yield 'no contents' => [[
            'name' => 'a',
        ], 'The "contents" of the part 1 must be a string, null given.'];
        yield 'a stream, as Guzzle accepts' => [[
            'name' => 'a',
            'contents' => fopen('php://memory', 'r'),
        ], 'The "contents" of the part 1 must be a string, resource (stream) given.'];
        yield 'a filename of another type' => [[
            'name' => 'a',
            'contents' => '1',
            'filename' => 1,
        ], 'The "filename" of the part 1 must be a string, int given.'];
        yield 'headers in a string' => [[
            'name' => 'a',
            'contents' => '1',
            'headers' => 'X-A: 1',
        ], 'The "headers" of the part 1 must be an array, string given.'];
        yield 'a header of another type' => [[
            'name' => 'a',
            'contents' => '1',
            'headers' => [
                'X-A' => 1,
            ],
        ], 'The header "X-A" of the part 1 must be a string, int given.'];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('invalidPartHeadersProvider')]
    public function testAPartHeaderCannotAddAnother(array $headers): void
    {
        $this->expectException(InvalidArgumentException::class);

        MultipartEncoder::encode([[
            'name' => 'a',
            'contents' => '1',
            'headers' => $headers,
        ]]);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidPartHeadersProvider(): iterable
    {
        yield 'in the value' => [[
            'X' => "1\r\nY: 2",
        ]];
        yield 'in the name' => [[
            "X: 1\r\nY" => '2',
        ]];
    }

    public function testALargeFileIsNotHeldTwiceInMemory(): void
    {
        $parts = [[
            'name' => 'f',
            'contents' => str_repeat('a', 16 * 1024 * 1024),
            'filename' => 'a.txt',
        ]];

        memory_reset_peak_usage();
        $before = memory_get_usage();
        [$body] = MultipartEncoder::encode($parts);

        $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertGreaterThan(16 * 1024 * 1024, fstat($body)['size']);
    }
}
