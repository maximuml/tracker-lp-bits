<?php

declare(strict_types=1);

namespace App\Support\Config;

final class CaptchaConfig extends Config
{
    public function attendanceEnabled(bool $default = true): bool
    {
        $attendance = $this->data['attendance'] ?? [];
        $value = is_array($attendance) ? ($attendance['enabled'] ?? $default) : $default;

        return $value === true || $value === 'yes' || $value === 1 || $value === '1';
    }
}
