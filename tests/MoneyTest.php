<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Tests;

use ClientLoop\Whmcs\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public static function amounts(): array
    {
        return [['10', '10.00'], ['10.5', '10.50'], ['0.07', '0.07'], [19.99, '19.99'], [1234, '1234.00'], ['0.00', '0.00']];
    }

    #[DataProvider('amounts')]
    public function testFormatsWithTwoDecimals(string|int|float $amount, string $formatted): void
    {
        self::assertSame($formatted, Money::format($amount));
    }

    public function testComparesWithoutFloatError(): void
    {
        self::assertTrue(Money::equals('0.30', 0.1 + 0.2));
        self::assertFalse(Money::equals('0.30', '0.31'));
    }

    #[DataProvider('invalid')]
    public function testRefusesWhatIsNotAnAmount(string $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::toCents($amount);
    }

    public static function invalid(): array
    {
        return [[''], ['-1.00'], ['1,000.00'], ['1.005'], ['abc']];
    }
}
