<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Mixed-narrowing helpers for legacy boundary values (request input,
 * legacy row arrays, cache reads). Centralising the is_numeric/is_scalar
 * ternaries keeps the narrowing semantics in one tested place instead of
 * repeating them at every call site.
 */
final class Cast
{
    public static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    public static function toFloat(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    public static function toStr(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public static function toFloat(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}
