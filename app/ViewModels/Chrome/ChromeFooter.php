<?php

declare(strict_types=1);

namespace App\ViewModels\Chrome;

use App\Support\AssetAppender;
use App\Support\Cast;
use App\Support\Html\SafeHtml;
use App\Support\PageLayoutContext;
use App\Support\QueryLog;

/**
 * Footer chrome data (ADR 0018): copyright/version line, page-generation
 * stats, the SQL/Redis debug block and the per-variant footer script list
 * plus the keyboard-shortcut and analytics snippets.
 */
final class ChromeFooter
{
    /**
     * @param  list<string>  $footScripts
     * @param  list<array{query: string, time: string}>  $debugQueries
     * @param  list<array{query: string, time: string}>  $debugLaravelQueries
     * @param  array<string, int>  $debugRedisReads
     * @param  array<string, int>  $debugRedisWrites
     */
    private function __construct(
        public readonly string $yearFounded,
        public readonly string $icpLicense,
        public readonly SafeHtml $versionHtml,
        public readonly bool $debugEnabled,
        public readonly array $debugQueries,
        public readonly array $debugLaravelQueries,
        public readonly array $debugRedisReads,
        public readonly array $debugRedisWrites,
        public readonly array $footScripts,
        public readonly SafeHtml $keyShortcutHtml,
        public readonly SafeHtml $analyticsHtml,
    ) {}

    public static function load(
        PageLayoutContext $context,
        string $variant,
        string $cspNonce,
    ): self {
        $debugEnabled = $context->enableSqlDebugTweak === 'yes' && $context->userClass() >= $context->sqlDebugTweak;
        $laravelQueries = [];
        if ($debugEnabled) {
            $laravelQueries = (array) QueryLog::all();
        }

        $keyShortcut = '';
        if ($context->addKeyShortcut !== '') {
            $keyShortcut = $context->addKeyShortcut;
            if ($cspNonce !== '') {
                $keyShortcut = (string) preg_replace('/<script(?![^>]*\snonce=)/i', '<script nonce="'.$cspNonce.'"', $keyShortcut);
            }
        }

        $analyticsCode = '';
        if ($context->analyticsCodeTweak !== '') {
            $analyticsCode = $context->analyticsCodeTweak;
            if ($cspNonce !== '') {
                $analyticsCode = (string) preg_replace('/<script(?![^>]*\snonce=)/i', '<script nonce="'.$cspNonce.'"', $analyticsCode);
            }
            $analyticsCode = "\n".$analyticsCode."\n";
        }

        // site.js reads this once at parse time (footer scripts run before
        // AssetAppender footer entries), so the lang map lives in the head.
        $siteLang = json_encode([
            'scrollTop' => __('index.scroll_to_top'),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
        AssetAppender::js("window.NX_SITE_LANG = $siteLang;", 'header', false, 'site-lang');

        return new self(
            yearFounded: substr($context->dateFounded, 0, 4) ?: '2007',
            icpLicense: $context->icpLicenseMain,
            versionHtml: SafeHtml::fromTrustedHtml(defined('VERSION') ? (string) \constant('VERSION') : ''),
            debugEnabled: $debugEnabled,
            debugQueries: array_values(array_map(
                static fn (mixed $query): array => ['query' => Cast::toStr(is_array($query) ? ($query['query'] ?? null) : null), 'time' => Cast::toStr(is_array($query) ? ($query['time'] ?? null) : null)],
                (array) $context->queryName,
            )),
            debugLaravelQueries: array_values(array_map(
                static fn (array $query): array => ['query' => Cast::toStr($query['raw_query'] ?? null), 'time' => Cast::toStr($query['time'] ?? null)],
                $laravelQueries,
            )),
            debugRedisReads: $context->cache?->keyHits('read') ?? [],
            debugRedisWrites: $context->cache?->keyHits('write') ?? [],
            footScripts: self::footScripts($variant),
            keyShortcutHtml: SafeHtml::fromStaffHtml($keyShortcut),
            analyticsHtml: SafeHtml::fromStaffHtml($analyticsCode),
        );
    }

    /**
     * Footer script list per variant: the modern chrome defers all shared
     * libraries to the footer, while the legacy variant keeps its
     * historical head-loaded set (page bodies may reference them during
     * parse).
     *
     * @return list<string>
     */
    private static function footScripts(string $variant): array
    {
        if ($variant === 'auth') {
            // Standalone auth pages (ADR 0020): CSRF wiring, the
            // consolidated toolkit bundle, and the auth bindings.
            return ['js/csrf.js', 'js/site.js', 'js/auth.js'];
        }

        // site.js is the consolidated always-on toolkit (ajax, ajaxbasic,
        // nx-tooltip, nx-zoom, common, goup, theme-toggle, nx-chrome,
        // nexus) — one footer request instead of nine. csrf.js stays
        // standalone (bare standalone pages load it alone), nx-layer.js
        // loads right before site.js in the footer (never render-blocking
        // in <head>), and toast.js stays opt-in via AssetAppender.
        return ['js/csrf.js', 'js/nx-layer.js', 'js/site.js'];
    }
}
