<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Backed enum for user privacy level.
 *
 * Mirrors the users.privacy column: 'strong', 'normal', 'low'.
 */
enum UserPrivacy: int
{
    case STRONG = 0;
    case NORMAL = 1;
    case LOW = 2;

    public function label(): string
    {
        return match ($this) {
            self::STRONG => 'Strong',
            self::NORMAL => 'Normal',
            self::LOW => 'Low',
        };
    }

    public function stringValue(): string
    {
        return match ($this) {
            self::STRONG => 'strong',
            self::NORMAL => 'normal',
            self::LOW => 'low',
        };
    }

    /**
     * Audit5 N04: users.privacy was converted from enum strings to tinyint
     * (strong=0) — read sites comparing against the literal 'strong' never
     * matched and leaked strong-privacy names. Single shared comparison.
     */
    public static function isStrong(int|string|null $value): bool
    {
        if (is_string($value) && ! is_numeric($value)) {
            return $value === 'strong';
        }

        return (int) $value === self::STRONG->value;
    }

    public static function fromStringSafe(?string $value): self
    {
        return match ($value) {
            'strong' => self::STRONG,
            'low' => self::LOW,
            'normal' => self::NORMAL,
            default => self::NORMAL,
        };
    }
}
