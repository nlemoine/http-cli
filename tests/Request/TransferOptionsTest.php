<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests\Request;

use InvalidArgumentException;
use n5s\HttpCli\Request\TransferOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TransferOptionsTest extends TestCase
{
    public function testDefaults(): void
    {
        $options = new TransferOptions();

        $this->assertSame(60.0, $options->timeout);
        $this->assertNull($options->idleTimeout);
        $this->assertNull($options->session);
        $this->assertNull($options->onHeaders);
        $this->assertNull($options->onBody);
    }

    public function testAZeroTimeoutMeansNoLimit(): void
    {
        $this->assertSame(0.0, (new TransferOptions(timeout: 0.0))->timeout);
    }

    #[DataProvider('provideInvalidLimits')]
    public function testRefusesAnInvalidTimeout(float $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The timeout must be a positive number of seconds, or 0 for no limit.');

        new TransferOptions(timeout: $timeout);
    }

    #[DataProvider('provideInvalidLimits')]
    public function testRefusesAnInvalidIdleTimeout(float $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The idle timeout must be a positive number of seconds.');

        new TransferOptions(idleTimeout: $timeout);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function provideInvalidLimits(): iterable
    {
        yield 'negative' => [-0.1];
        yield 'not a number' => [NAN];
        yield 'infinite' => [INF];
    }

    public function testRefusesAnIdleTimeoutOfZero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The idle timeout must be a positive number of seconds.');

        new TransferOptions(idleTimeout: 0.0);
    }
}
