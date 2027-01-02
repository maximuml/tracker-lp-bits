<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Smiley markup helpers extracted from `include/functions.php`
 * (Phase 5 of the legacy migration).
 *
 * Backs `getSmileIt` / `smile_row`. Every method returns a string;
 * the legacy proxies forwarded the return value already.
 *
 * Lives under `App\Support` because all methods are pure — no DI,
 * no DB, no globals.
 */
final class Smilies
{
    /**
     * Hand-picked smiley indices rendered in the quick reply row,
     * verbatim from the legacy `smile_row()` body. Order matters —
     * existing pages depend on this exact sequence.
     */
    private const QUICK_NUMBERS = [
        4, 5, 39, 25, 11, 8, 10, 15, 27, 57,
        42, 122, 52, 28, 29, 30, 176,
    ];

    public static function link(string $formname, string $taname, int $smilyNumber): Htmlable
    {
        return view('components.support.smile-link', [
            'formname' => $formname,
            'taname' => $taname,
            'n' => $smilyNumber,
        ]);
    }

    public static function quickRow(string $formname, string $taname): Htmlable
    {
        $links = [];
        foreach (self::QUICK_NUMBERS as $smilyNumber) {
            $links[] = self::link($formname, $taname, $smilyNumber);
        }

        return new HtmlString(trim(view('components.support.smile-row', ['links' => $links])->render()));
    }

    /**
     * Return the web-relative path for a numbered smiley image (e.g.
     * "/pic/smilies/1.gif"), or null when the directory or number is absent.
     *
     * Drained from `get_smile()` in `include/functions.php`. Uses a static
     * cache keyed by the filename stem.
     */
    public static function pathFor(int $number): ?string
    {
        static $paths;
        if ($paths === null) {
            $paths = [];
            $prefix = Path::resolve('public', ROOT_PATH);
            $files = glob(Path::resolve('public/pic/smilies', ROOT_PATH).'/*');
            if ($files !== false) {
                foreach ($files as $value) {
                    $subPath = substr((string) $value, strlen($prefix));
                    $basename = basename($subPath);
                    $key = strstr($basename, '.', true);
                    if ($key !== false) {
                        $paths[$key] = $subPath;
                    }
                }
            }
        }

        /** @var array<int|string, string> $paths */
        return $paths[(string) $number] ?? null;
    }
}
