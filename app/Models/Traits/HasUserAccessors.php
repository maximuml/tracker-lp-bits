<?php

declare(strict_types=1);

namespace App\Models\Traits;

use App\Http\Middleware\Locale;
use App\Support\Avatar;
use App\Support\Cast;
use App\Support\Format;
use App\Support\Logger;
use App\Support\UserDisplay;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Eloquent attribute accessors / mutators for the User model.
 */
trait HasUserAccessors
{
    public function isDonating(): bool
    {
        $rawDonorUntil = $this->getRawOriginal('donoruntil');
        $donorUntil = $this->donoruntil;
        if (
            $this->donor === true
            && ($rawDonorUntil === null || $rawDonorUntil == '0000-00-00 00:00:00' || ($donorUntil instanceof Carbon && $donorUntil->gte(Carbon::now())))
        ) {
            return true;
        }

        return false;
    }

    public function getLocaleAttribute(): string
    {
        $locale = null;
        if (UserDisplay::currentId() == $this->id) {
            $locale = Locale::getLocaleFromCookie();
        }
        if (! $locale) {
            $lang = $this->language?->site_lang_folder ?: 'en';
            $locale = Locale::$languageMaps[$lang] ?? 'en';
        }

        return $locale;
    }

    public function getSiteLangFolderAttribute(): string
    {
        return 'en';
    }

    /** @return Attribute<string, mixed> */
    protected function uploadedText(): Attribute
    {
        /** @var Attribute<string, mixed> $attribute */
        $attribute = new Attribute(
            get: fn (mixed $value, array $attributes) => Format::size(Cast::toFloat($attributes['uploaded'] ?? 0))
        );

        return $attribute;
    }

    /** @return Attribute<string, mixed> */
    protected function downloadedText(): Attribute
    {
        /** @var Attribute<string, mixed> $attribute */
        $attribute = new Attribute(
            get: fn (mixed $value, array $attributes) => Format::size(Cast::toFloat($attributes['downloaded'] ?? 0))
        );

        return $attribute;
    }

    /** @return Attribute<string, mixed> */
    protected function genderText(): Attribute
    {
        /** @var Attribute<string, mixed> $attribute */
        $attribute = new Attribute(
            get: fn (mixed $value, array $attributes) => \App\Support\Locale::trans('user.genders.'.Cast::toStr($attributes['gender'] ?? ''), [], null)
        );

        return $attribute;
    }

    protected function getTwoFactorAuthenticationStatusAttribute(): string
    {
        return $this->two_step_secret != '' ? 'yes' : 'no';
    }

    /**
     * @param  mixed  $value
     */
    public function getAvatarAttribute($value): string
    {
        if (is_string($value) && $value) {
            if (substr($value, 0, 4) == 'http') {
                return $value;
            } else {
                Logger::writeWithContext((string) "user: {$this->id} avatar: {$value} is not valid url.", (string) 'info', (bool) false);
            }
        }

        return Avatar::forUser((int) $this->id, '');

    }
}
