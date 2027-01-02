<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Html\SafeHtml;
use Illuminate\View\View;

/**
 * Stateless string helpers extracted from `include/functions.php`.
 *
 * Phase 5 of the legacy migration.
 * The legacy procedural helpers
 *
 *   - `add_s()`        (pick `''` / `"s"` / `"es"` suffix by count)
 *   - `is_or_are()`    (pick `"is"` / `"are"` by count)
 *   - `random_str()`   (legacy "visually unambiguous" code generator)
 *   - `hide_text()`    (HTML span wrapper for spoiler-style hidden text)
 *   - `get_agent()`    (truncate a BitTorrent client user-agent at `;`)
 *
 * all collapse into the static methods below. `add_s` and `is_or_are`
 * are different consumers of the same picker, so they share one
 * `pluralize()` method — the proxies in `include/functions.php` thread
 * the language-aware strings from `$lang_functions` through to it.
 *
 * Lives under `App\Support` (not `App\Services`) because every method
 * is pure — no DI, no DB, no config, no global state. Same convention
 * as {@see Ratio}, {@see Validators}, {@see Format}.
 */
final class Strings
{
    /**
     * The legacy "visually unambiguous" alphabet used by `random_str()`.
     *
     * 21 characters, deliberately excluding lookalikes: no `0`/`O`, no
     * `1`/`I`/`l`, no lowercase letters, no `J`/`K`/`L`/`Q`/`S`/`T`/`U`/
     * `V`/`W`/`X`/`Y`/`Z`. Preserved exactly so existing confirm-code
     * call sites (`public/usercp.php`, captcha driver) keep emitting
     * codes that look familiar to operators reviewing logs.
     */
    private const RANDOM_CODE_ALPHABET = [
        'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'P', 'R', 'M', 'N',
        '1', '2', '3', '4', '5', '6', '7', '8', '9',
    ];

    /**
     * Pick a string by count. Used by the legacy `add_s()` (with
     * `$singular = ''` and `$plural` being one of `text_s` / `text_es`)
     * and by `is_or_are()` (with `text_is` / `text_are`).
     *
     * The threshold is `> 1`, not `>= 2`, so a fractional count like
     * `1.5` already triggers the plural form. That's the legacy
     * contract — most call sites pass integer counts but a handful
     * use ratios.
     */
    public static function pluralize(int|float $num, string $singular, string $plural): string
    {
        return $num > 1 ? $plural : $singular;
    }

    /**
     * Context-aware plural suffix helper. Mirrors legacy `add_s()`.
     */
    public static function addS(int|float $num, bool $es = false): string
    {

        return self::pluralize($num, '', $es ? (('')) : (__('functions.text_s')));
    }

    /**
     * Context-aware "is/are" helper. Mirrors legacy `is_or_are()`.
     */
    public static function isOrAre(int|float $num): string
    {

        return self::pluralize($num, __('functions.text_is'), __('functions.text_are'));
    }

    /**
     * Generate a random code of length `$length` from the legacy
     * visually-unambiguous alphabet. Uses `random_int()` (CSPRNG) —
     * the alphabet is unchanged, only the entropy source is stronger
     * than the legacy `rand()`.
     */
    public static function randomCode(int $length): string
    {
        $count = count(self::RANDOM_CODE_ALPHABET);
        $str = '';
        for ($i = 1; $i <= $length; $i++) {
            $str .= self::RANDOM_CODE_ALPHABET[random_int(0, $count - 1)];
        }

        return $str;
    }

    /**
     * Wrap text in a `<span class="hidden-text">…</span>` element.
     * Used in user-details and user-cp pages to display IPs / emails
     * that get progressively revealed via CSS hover.
     *
     * Does NOT escape the input — every existing call site already
     * passes an escaped value (e.g. an IP address). Pinned by test.
     */
    public static function hidden(string $text): View
    {
        return view('components.support.span-class', [
            'cls' => 'hidden-text',
            'text' => SafeHtml::fromTrustedHtml($text),
        ]);
    }

    /**
     * Case-insensitive substring highlight. Wraps each match of
     * `$needle` inside `$haystack` with `$open` / `$close`, preserving
     * the original case of each match (via `substr` after `stristr`).
     * Empty needle returns `$haystack` unchanged. Pinned by the legacy
     * `highlight()` contract; do not switch to `preg_replace` — `$needle`
     * is user-supplied and may contain regex metacharacters.
     */
    public static function highlight(
        string $needle,
        string $haystack,
        ?string $open = null,
        ?string $close = null,
    ): SafeHtml {
        $open ??= trim(view('components.support.hl-open')->render());
        $close ??= trim(view('components.support.hl-close')->render());
        if ($needle === '') {
            return SafeHtml::fromTrustedHtml($haystack);
        }
        // Audit5 N08: the old loop re-applied str_replace to the whole
        // mutated string, so matches landing inside the just-inserted
        // markup wrapped again — exponential growth on adversarial input.
        // Single pass over the original text, never re-scanning output,
        // never touching tag interiors, hard cap on replacements.
        $segments = preg_split('/(<[^>]*>)/', $haystack, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($segments === false) {
            return SafeHtml::fromTrustedHtml($haystack);
        }
        // The haystack is escaped HTML: match the escaped needle and step
        // over whole entities so a mark never lands inside one.
        $quoted = preg_quote(htmlspecialchars($needle, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false), '/');
        $quoted = str_replace(['"', "'"], ['(?:"|&quot;)', "(?:'|&#0?39;|&apos;)"], $quoted);
        $pattern = '/'.$quoted.'|&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);(*SKIP)(*F)/i';
        $result = '';
        $replacements = 0;
        foreach ($segments as $i => $segment) {
            if ($i % 2 === 1 || $segment === '' || $replacements >= 1000) {
                $result .= $segment;

                continue;
            }
            $segment = preg_replace_callback(
                $pattern,
                fn (array $match): string => $open.$match[0].$close,
                $segment,
                1000 - $replacements,
                $count,
            ) ?? $segment;
            $replacements += $count;
            $result .= $segment;
        }

        return SafeHtml::fromTrustedHtml($result);
    }

    /**
     * Return the BitTorrent client portion of a user-agent string —
     * everything up to (but not including) the first `;`. If there
     * is no semicolon, the whole string is returned.
     *
     * Legacy callers (`public/userdetails.php`, `public/viewpeerlist.php`,
     * `public/getusertorrentlistajax.php`, `TorrentRepository`) use
     * this to strip the operating-system tail from agent strings like
     * `"Transmission/3.00; Mac OS X 14.0"`, leaving just `Transmission/3.00`
     * for the peer-list display.
     *
     * Matches `get_agent($peer_id, $agent)` exactly. The legacy
     * signature took an unused `$peer_id` argument; this method
     * drops it because no behaviour ever depended on it.
     */
    public static function userAgentClient(string $agent): string
    {
        $semicolon = strpos($agent, ';');

        // Legacy `get_agent()` used `== false` (loose), so a leading
        // semicolon (strpos returns 0) falls through and returns the
        // whole string rather than an empty substring.
        return $semicolon == false
            ? $agent
            : substr($agent, 0, $semicolon);
    }

    /**
     * Remove BBCode tags and HTML tags from `$text`, leaving plain text.
     *
     * Mirrors `strip_all_tags()`: strips parameter-less BBCode tags,
     * strips parameterised BBCode tags (including their attributes),
     * expands `[emNN]` emoji references to the configured emoji value,
     * and finally calls PHP's `strip_tags()` and `trim()`.
     */
    public static function stripAllTags(string $text): string
    {
        $bbTags = [
            '[*]', '[b]', '[/b]', '[i]', '[/i]', '[u]', '[/u]', '[s]', '[/s]', '[pre]', '[/pre]', '[quote]', '[/quote]',
            '[/color]', '[/font]', '[/size]', '[/url]', '[/youtube]', '[/spoiler]',
        ];
        $text = str_replace($bbTags, '', $text);

        $pattern = '/\[url=.*\]|\[color=.*\]|\[font=.*\]|\[size=.*\]|\[youtube.*\]|\[spoiler.*\]/isU';
        $text = (string) preg_replace($pattern, '', $text);

        static $emoji = null;
        if ($emoji === null) {
            $emoji = Config::get('emoji', null);
        }
        /** @var array<int|string, string>|null $emoji */
        $text = (string) preg_replace_callback('/\[em([1-9][0-9]*)\]/isU', function (array $matches) use ($emoji) {
            return $emoji[$matches[1]] ?? '';
        }, $text);

        $text = strip_tags($text);

        return trim($text);
    }

    /**
     * Recursively `stripslashes()` a string or (arbitrarily nested)
     * array, preserving array keys. Backs the legacy `ssr()` helper
     * that was applied to whole request payloads to undo the
     * `magic_quotes_gpc` escaping of PHP < 5.4.
     *
     * Strings are unescaped; arrays are walked depth-first. Keys are
     * left untouched (the legacy only ever recursed into values).
     * Modern PHP no longer adds the slashes automatically, but a
     * hand-crafted payload can still contain them, so the unescape is
     * preserved bit-for-bit for any call site that still routes input
     * through `ssr()`.
     *
     * One deliberate divergence: the legacy `else` branch ran
     * `stripslashes()` on every non-array leaf, which would coerce a
     * non-string scalar (e.g. an `int`) to a `string`. `ssr()` only
     * ever received request data (`$_REQUEST`/`$_GET`/`$_POST`), whose
     * leaves are always strings or nested arrays, so non-string
     * scalars are returned unchanged here rather than coerced — safer
     * for any non-request caller and identical for every real one.
     *
     * @param  array<array-key, mixed>|string  $value
     * @return array<array-key, mixed>|string
     */
    public static function stripSlashesDeep(array|string $value): array|string
    {
        if (is_array($value)) {
            return array_map(
                static fn ($item) => is_array($item) || is_string($item)
                    ? self::stripSlashesDeep($item)
                    : $item,
                $value,
            );
        }

        return stripslashes($value);
    }

    /**
     * Pad a binary info-hash to 20 bytes.
     *
     * Mirrors `hash_pad()`: reads the value from a stream resource if
     * necessary, then applies `str_pad($hash, 20)`.
     */
    public static function padHash(mixed $hash): string
    {
        if (is_resource($hash)) {
            rewind($hash);
            $hash = stream_get_contents($hash);
        }

        return str_pad(Cast::toStr($hash), 20);
    }

    /**
     * Recursively escape a scalar or array for safe HTML output.
     *
     * Mirrors `nexus_escape()`: `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`
     * on every string leaf.
     *
     * @return array<array-key, mixed>|string
     */
    public static function escapeHtml(mixed $data): array|string
    {
        if (is_array($data)) {
            return array_map(self::escapeHtml(...), $data);
        }

        return htmlspecialchars(Cast::toStr($data), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Convert a PHP class namespace to a dot-snake representation.
     *
     * Mirrors `convertNamespaceToSnake()`: backslashes and `::` become
     * underscores and dots.
     */
    public static function namespaceToSnake(string $str): string
    {
        return str_replace(['\\', '::'], ['_', '.'], $str);
    }
}
