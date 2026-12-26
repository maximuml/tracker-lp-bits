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
     * Fixed scale for every money/bonus arithmetic result. The PHP default
     * (bcmath.scale = 0) silently truncates fractions — with a decimal(20,1)
     * balance column that made every fractional purchase undercharge.
     */
    private const SCALE = 10;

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

    /**
     * The single addition entry point — always scale-aware, never padded.
     *
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function add(string $left, string $right): string
    {
        return self::normalize(bcadd($left, $right, self::SCALE));
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function sub(string $left, string $right): string
    {
        return self::normalize(bcsub($left, $right, self::SCALE));
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function mul(string $left, string $right): string
    {
        return self::normalize(bcmul($left, $right, self::SCALE));
    }

    /**
     * Round half away from zero to $scale decimals — matches how MySQL
     * rounds decimal(20,1) columns on write, so values computed here land
     * identically in storage. Implemented as truncate-after-half-unit in
     * the sign's direction.
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function roundHalfAwayFromZero(string $value, int $scale): string
    {
        $sign = bccomp($value, '0', self::SCALE) < 0 ? '-' : '';
        $halfUnit = $sign.'0.'.str_repeat('0', $scale).'5';

        // '0.' + digits + optional sign is numeric by construction, but
        // the concatenation type does not carry that. // @phpstan-ignore argument.type
        return self::normalize(bcadd($value, $halfUnit, $scale));
    }

    /**
     * bc* with an explicit scale right-pads the fraction ('100.2000000000');
     * callers compare and interpolate the result as a string, so the
     * padding is observable. Stripping it keeps the value numerically
     * identical and string-compatible with a scale-less bc* result.
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function normalize(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }
        $trimmed = rtrim(rtrim($value, '0'), '.');
        $normalized = ($trimmed === '-0' || $trimmed === '') ? '0' : $trimmed;

        // Trimming zeros and a trailing dot off a bc* result cannot produce
        // a non-numeric string — the worst cases are '' and '-0', handled
        // above — but the type checker cannot see it.
        /** @var numeric-string $normalized */
        return $normalized;
    }
}
