<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

use InvalidArgumentException;

final class Money
{
    /** Minor units of a decimal amount such as "12.5", without going through a float. */
    public static function toCents(string|int|float $amount): int
    {
        $text = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);
        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $parts) !== 1) {
            throw new InvalidArgumentException('Not a money amount: "' . $text . '"');
        }
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function format(string|int|float $amount): string
    {
        $cents = self::toCents($amount);
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function equals(string|int|float $a, string|int|float $b): bool
    {
        return self::toCents($a) === self::toCents($b);
    }
}
