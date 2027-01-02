<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Middleware\Locale as LocaleMiddleware;
use App\Models\Language;
use App\Models\Setting;
use App\Repositories\LanguageRepository;
use App\Support\Config\SiteConfig;

/**
 * Legacy locale helpers extracted from `include/functions.php`.
 *
 * Backs `get_langfolder_cookie()`, `get_user_lang()` and
 * `get_langfile_path()` with the cookie / DB / path-building parts
 * separated. The global `$CURLANGDIR` mutation stays in the legacy
 * proxy so the class itself is side-effect free.
 */
final class Locale
{
    /**
     * Pick the active language folder from the `c_lang_folder` cookie,
     * falling back to the configured default language.
     *
     * Mirrors `get_langfolder_cookie()`.
     */
    /**
     * Return the list of available language folders.
     *
     * Mirrors `get_langfolder_list()`.
     *
     * @return array<int, string>
     */
    public static function available(): array
    {
        return array_values(array_map(static fn (mixed $v): string => Cast::toStr($v), Language::listAvailable()));
    }

    public static function folderFromCookie(?string $cookieValue, bool $transToLocale = false): string
    {
        $default = Setting::getDefaultLang();
        $lang = '';

        if ($cookieValue === null || $cookieValue === '') {
            $lang = $default;
        } else {
            $allowed = Language::listAvailable();
            $enabled = Language::listEnabled();
            foreach ($allowed as $folder) {
                if ($folder === $cookieValue && in_array($folder, $enabled, true)) {
                    $lang = $cookieValue;
                    break;
                }
            }
        }

        if ($lang === '') {
            $lang = $default;
        }

        if ($transToLocale) {
            return LocaleMiddleware::$languageMaps[$lang] ?? 'en';
        }

        return $lang;
    }

    /**
     * Return the `site_lang_folder` for the given language id, or
     * `$default` when the id is unknown.
     *
     * Mirrors `validlang()`.
     */
    public static function folderForId(int|string $langId, string $default = 'en'): string
    {
        return self::languageRepository()->getFolderForId((int) $langId, $default);
    }

    /**
     * Context-aware wrapper for {@see folderForId()}.
     */
    public static function folderForIdWithContext(int|string $langId): string
    {
        return self::folderForId($langId, SiteConfig::current()->main->defaultLang('en'));
    }

    /**
     * Set the `c_lang_folder` cookie.
     *
     * Mirrors `set_langfolder_cookie()`.
     */
    public static function setFolderCookie(string $folder, int $expires = 0x7FFFFFFF): void
    {
        if ($expires !== 0x7FFFFFFF) {
            $expires = time() + $expires;
        }

        setcookie('c_lang_folder', $folder, $expires, '/', '', Url::isSecure(), true);
    }

    /**
     * Return the language id for the given folder name, falling back to
     * the current cookie folder when none is provided.
     *
     * Mirrors `get_langid_from_langcookie()`.
     */
    public static function idFromCookie(string $lang = ''): int
    {
        if ($lang === '') {
            $lang = self::folderFromCookie(RequestValues::cookieValue('c_lang_folder'));
        }

        return self::idFromFolder($lang);
    }

    /**
     * Return the language id for the given folder name.
     */
    public static function idFromFolder(string $lang): int
    {
        return self::languageRepository()->getIdFromFolder($lang);
    }

    /**
     * Return the list of languages usable for a given scope.
     *
     * Mirrors `langlist($type, $enabled)`.
     *
     * @param  string  $type  e.g. 'rule_lang', 'site_lang'
     * @return array<int, array<string, mixed>>
     */
    public static function languageList(string $type, ?bool $enabled = null): array
    {
        return self::languageRepository()->getLanguageList($type, $enabled);
    }

    /**
     * Return the language id for the current language folder, defaulting
     * to English (6) if none is found.
     *
     * Mirrors `get_guest_lang_id()`.
     */
    public static function guestId(string $langFolder): int
    {
        return self::languageRepository()->getGuestId($langFolder);
    }

    /**
     * Return the current request's language folder (legacy `$CURLANGDIR`).
     */
    public static function currentLangDir(string $default = ''): string
    {
        return PageState::instance()->langDir($default);
    }

    /**
     * Context-aware wrapper for {@see guestId()}.
     */
    public static function guestIdWithContext(): int
    {
        return self::guestId(self::currentLangDir());
    }

    /**
     * Legacy `nexus_trans()` helper. Delegates to the Laravel translator.
     *
     * @param  array<string, mixed>  $replace
     */
    public static function trans(string $key, array $replace = [], ?string $locale = null): string
    {
        if ($locale === null) {
            $locale = self::folderFromCookie(RequestValues::cookieValue('c_lang_folder', ''), (bool) true);
        }

        /** @var array<string, int|float|string|null> $replace */
        return trans($key, $replace, $locale);
    }

    /**
     * Return the locale (e.g. `zh-CN`, `en`) for the given user id.
     *
     * Mirrors `get_user_locale()`.
     */
    public static function userLocale(int $uid): string
    {
        return self::languageRepository()->getUserLocale($uid);
    }

    private static function languageRepository(): LanguageRepository
    {
        return app(LanguageRepository::class);
    }
}
