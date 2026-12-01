<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Finite-float to bcmath-string bridge: PHP casts INF/NAN to the
 * non-numeric strings 'INF'/'NAN', so a bare `(string) $float` is not a
 * numeric-string for the type checker. The is_numeric guard excludes
 * exactly those two cases and lets every bc* call site pass a proven
 * numeric-string.
 */
final class Decimal
{
    /**
     * @return numeric-string
     */
    public static function of(float $value): string
    {
        $str = (string) $value;
        if (! is_numeric($str)) {
            throw new \InvalidArgumentException('Decimal::of() requires a finite float.');
        }

        return $str;
    }
}
