<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Config\SiteConfig;
use Illuminate\Support\Facades\Cache;
use RobThree\Auth\TwoFactorAuth;

class TwoFactorAuthHelper
{
    private static function getTfa(): TwoFactorAuth
    {
        return new TwoFactorAuth(new LocalQrCodeProvider, SiteConfig::current()->basic->siteName());
    }

    public static function createSecret(int $bits = 80): string
    {
        return self::getTfa()->createSecret($bits);
    }

    public static function verifyCode(string $secret, string $code): bool
    {
        // The ±1-period window makes every code valid for up to ~90 s;
        // without a burn-after-use marker the same intercepted code can be
        // replayed inside that window. Cache::add is atomic, so the first
        // presenter wins and any replay fails.
        $markerKey = 'tfa_used:'.hash('sha256', $secret.'|'.$code);
        if (! Cache::add($markerKey, 1, 120)) {
            return false;
        }

        return self::getTfa()->verifyCode($secret, $code);
    }

    public static function qrCodeUrl(string $label, string $secret, int $size = 200): string
    {
        return LocalQrCodeProvider::dataUri(self::getTfa()->getQRText($label, $secret), $size);
    }
}
