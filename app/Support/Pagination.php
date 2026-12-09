<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Html\SafeHtml;
use App\ViewModels\PagerLinkViewModel;
use App\ViewModels\PagerViewModel;

/**
 * Stateless pagination-HTML renderer extracted from
 * `include/functions.php` (Phase 5 of the legacy migration).
 *
 * The legacy procedural helper
 *
 *   - `pager($rpp, $count, $href, $opts, $pagename)`
 *
 * collapses into the static method below. The legacy function now
 * proxies here.
 *
 * Lives under `App\Support` (not `App\Services`) because the method
 * is pure — no DI, no DB, no config, no global state. Same convention
 * as {@see Format}, {@see Html}, {@see Token}, {@see Strings}.
 *
 * Every method's contract is pinned by a unit test in
 * `tests/Unit/Support/PaginationTest.php`.
 */
final class Pagination
{
    /**
     * Build the legacy paginator HTML and SQL fragment.
     *
     * Returns an indexed array with the same shape as the legacy
     * `pager()`:
     *
     *   [0] => pagertop    (SafeHtml — prev/next + page links, top variant)
     *   [1] => pagerbottom (SafeHtml — page links + prev/next, bottom variant)
     *   [2] => limit clause ("limit N offset M")
     *   [3] => start offset (int)
     *   [4] => rows per page (int)
     *   [5] => current page (int)
     *   [6] => <x-pagination> prop map (page/pages/href/labels/zeroBased)
     *
     * The method is intentionally **not** responsible for setting the
     * global `$add_key_shortcut` — the legacy proxy still does that
     * by calling `key_shortcut()` on the result.
     *
     * @param  int  $rpp  Rows per page
     * @param  int  $count  Total row count
     * @param  string  $href  Base URL with trailing `&` or `?` for appending the page param
     * @param  int  $page  Current page (0-indexed)
     * @param  int  $pages  Total number of pages
     * @param  array<string, string>  $labels  Translated label strings:
     *                                         'prev', 'next', 'alt_prev_title', 'alt_next_title',
     *                                         'shift_prev_title', 'shift_next_title'
     * @param  string  $pagename  Query-param name for the page number
     * @param  bool  $isPresto  Whether the user-agent is Opera/Presto
     * @return array{0: SafeHtml, 1: SafeHtml, 2: string, 3: int, 4: int, 5: int, 6: array{page: int, pages: int, href: string, prevLabel: string, nextLabel: string, zeroBased: bool}}
     */
    public static function render(
        int $rpp,
        int $count,
        string $href,
        int $page,
        int $pages,
        array $labels,
        string $pagename = 'page',
        bool $isPresto = false,
    ): array {
        $mp = $pages - 1;

        $prevTitle = $isPresto
            ? ($labels['shift_prev_title'] ?? '')
            : ($labels['alt_prev_title'] ?? '');
        $nextTitle = $isPresto
            ? ($labels['shift_next_title'] ?? '')
            : ($labels['alt_next_title'] ?? '');

        $links = [];
        if ($count) {
            $dotted = 0;
            $dotspace = 3;
            $dotend = $pages - $dotspace;
            $curdotend = $page - $dotspace;
            $curdotstart = $page + $dotspace;

            for ($i = 0; $i < $pages; $i++) {
                if (($i >= $dotspace && $i <= $curdotend) || ($i >= $curdotstart && $i < $dotend)) {
                    if (! $dotted) {
                        $links[] = new PagerLinkViewModel(dots: true, start: '', end: '', url: null, num: null);
                    }
                    $dotted = 1;

                    continue;
                }
                $dotted = 0;
                $start = $i * $rpp + 1;
                $end = min($start + $rpp - 1, $count);
                $links[] = new PagerLinkViewModel(
                    dots: false,
                    start: (string) $start,
                    end: (string) $end,
                    url: $i != $page ? $href.$pagename.'='.$i : null,
                    num: $i + 1,
                );
            }
        }

        $vm = new PagerViewModel(
            prevTitle: $prevTitle,
            prevLabel: $labels['prev'] ?? '',
            prevUrl: $page >= 1 ? $href.$pagename.'='.($page - 1) : null,
            nextTitle: $nextTitle,
            nextLabel: $labels['next'] ?? '',
            nextUrl: $page < $mp && $mp >= 0 ? $href.$pagename.'='.($page + 1) : null,
            links: $links,
        );

        $startOffset = $page * $rpp;

        return [
            SafeHtml::fromView('pagination.pager', ['vm' => $vm, 'top' => true]),
            SafeHtml::fromView('pagination.pager', ['vm' => $vm, 'top' => false]),
            "limit $rpp offset $startOffset",
            $startOffset,
            $rpp,
            $page,
            [
                'page' => $page + 1,
                'pages' => $pages,
                'href' => $href.$pagename.'={page}',
                'prevLabel' => $labels['prev'] ?? '',
                'nextLabel' => $labels['next'] ?? '',
                'zeroBased' => true,
            ],
        ];
    }

    /**
     * Resolve the current page from a raw request value.
     *
     * The legacy `pager()` computed `$page` from `$_GET[$pagename]`
     * with fallback to either `0` or `lastpagedefault` depending on
     * `$opts['lastpagedefault']`. This helper encapsulates that
     * resolution so the proxy can pre-compute and pass the clean
     * `$page` integer to {@see render()}.
     *
     * @param  int|string|null  $raw  Raw `$_GET[$pagename]` value
     * @param  int  $count  Total row count
     * @param  int  $rpp  Rows per page
     * @param  bool  $lastPageDefault  Whether to default to the last page
     */
    /**
     * Full legacy pager: resolve page from `$_GET`, build labels from
     * legacy globals, record the key-shortcut script in PageState and return the
     * same array shape as the legacy `pager()` helper.
     *
     * Backs the `pager()` helper.
     */
    /**
     * @param  array<string, mixed>  $opts
     * @return array{0: SafeHtml, 1: SafeHtml, 2: string, 3: int, 4: int, 5: int, 6: array{page: int, pages: int, href: string, prevLabel: string, nextLabel: string, zeroBased: bool}}
     */
    public static function pager(int $rpp, int $count, string $href, array $opts = [], string $pagename = 'page'): array
    {
        $href = self::resolveHref($href);
        $pages = (int) ceil($count / $rpp);
        $rawPage = request()->query($pagename);
        if (! is_scalar($rawPage) || is_bool($rawPage)) {
            $rawPage = null;
        } elseif (is_float($rawPage)) {
            $rawPage = (int) $rawPage;
        }
        $page = self::resolvePage($rawPage, $count, $rpp, ! empty($opts['lastpagedefault']));

        $userAgent = RequestValues::serverValue('HTTP_USER_AGENT');
        $isPresto = str_contains($userAgent, 'Presto');
        $labels = [
            'prev' => (string) (__('functions.text_prev')),
            'next' => (string) (__('functions.text_next')),
            'alt_prev_title' => (string) (__('functions.text_alt_pageup_shortcut')),
            'alt_next_title' => (string) (__('functions.text_alt_pagedown_shortcut')),
            'shift_prev_title' => (string) (__('functions.text_shift_pageup_shortcut')),
            'shift_next_title' => (string) (__('functions.text_shift_pagedown_shortcut')),
        ];

        $result = self::render($rpp, $count, $href, $page, $pages, $labels, $pagename, $isPresto);
        PageState::instance()->setKeyShortcutScript((string) Html::keyShortcutScript($page, $pages - 1));

        return $result;
    }

    /**
     * Anchor a query-only `?foo=bar` base to the current request path —
     * canonicalises the link instead of relying on URL resolution.
     */
    public static function resolveHref(string $href): string
    {
        if (str_starts_with($href, '?')) {
            return request()->getPathInfo().$href;
        }

        return $href;
    }

    public static function resolvePage(
        int|string|null $raw,
        int $count,
        int $rpp,
        bool $lastPageDefault = false,
    ): int {
        if ($rpp <= 0) {
            return 0;
        }

        $maxPage = (int) ceil($count / $rpp) - 1;
        if ($maxPage < 0) {
            $maxPage = 0;
        }

        $pageDefault = 0;
        if ($lastPageDefault) {
            $pageDefault = $maxPage;
        }

        if ($raw === null) {
            return $pageDefault;
        }

        $page = (int) $raw;

        if ($page < 0) {
            return $pageDefault;
        }

        if ($page > $maxPage) {
            return $maxPage;
        }

        return $page;
    }
}
