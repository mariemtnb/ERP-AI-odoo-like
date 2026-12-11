<?php

namespace App\Support;

/**
 * Money precision for the Tunisian dinar.
 *
 * One dinar is 1000 millimes, so every amount and unit price is stored and
 * rounded to 3 decimals. EPSILON is half a millime: two amounts closer than
 * that are the same amount (used for balance and settlement checks).
 */
final class Money
{
    public const SCALE = 3;

    public const EPSILON = 0.0005;

    /** Eloquent cast for money columns. */
    public const CAST = 'decimal:3';

    public static function round(float|int|string|null $value): float
    {
        return round((float) $value, self::SCALE);
    }

    public static function equals(float $a, float $b): bool
    {
        return abs($a - $b) < self::EPSILON;
    }
}
