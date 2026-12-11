<?php

namespace App\Services\Pos;

class PosMoney
{
    public const MAX_MINOR = 999_999_999_999;

    public const INPUT_RULE = 'regex:/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/';

    public static function minorUnits(string $decimal): int
    {
        $negative = str_starts_with($decimal, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($decimal, '-'), 2), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return $negative ? -$minor : $minor;
    }

    public static function decimal(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }

    public static function taxBasisPoints(): ?int
    {
        $configured = config('pos.tax_basis_points');

        if ((! is_int($configured) && ! is_string($configured))
            || preg_match('/\A(?:0|[1-9][0-9]{0,3}|10000)\z/', (string) $configured) !== 1) {
            return null;
        }

        return (int) $configured;
    }

    public static function tax(int $subtotal, int $basisPoints): int
    {
        return intdiv($subtotal * $basisPoints + 5000, 10000);
    }
}
