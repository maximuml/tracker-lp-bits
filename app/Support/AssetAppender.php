<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Html\SafeHtml;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Request;

#[Scoped]
final class AssetAppender
{
    /** @var array<string, int|false> */
    private static array $mtimeCache = [];

    /** @var array<string, string> */
    private array $appendHeaders = [];

    /** @var array<string, string> */
    private array $appendFooters = [];

    private static function state(): self
    {
        return app(self::class);
    }

    public static function js(string $js, string $position, bool $isFile, ?string $key = null): void
    {
        if ($isFile) {
            $append = trim(view('components.support.js-append', ['src' => $js])->render());
        } else {
            $nonce = self::cspNonce();
            $append = trim(view('components.support.js-append', ['content' => SafeHtml::fromTrustedHtml($js), 'nonce' => $nonce])->render());
        }
        self::appendJsCss($append, $position, $key);
    }

    public static function css(string $css, string $position, bool $isFile, ?string $key = null): void
    {
        if ($isFile) {
            $append = trim(view('components.support.css-append', ['src' => $css])->render());
        } else {
            $nonce = self::cspNonce();
            $append = trim(view('components.support.css-append', ['content' => SafeHtml::fromTrustedHtml($css), 'nonce' => $nonce])->render());
        }
        self::appendJsCss($append, $position, $key);
    }

    /**
     * Append raw markup (e.g. a `<template>` consumed by nx-layer) to a
     * position — unlike js()/css() the string is emitted verbatim.
     */
    public static function html(string $html, string $position, ?string $key = null): void
    {
        self::appendJsCss($html, $position, $key);
    }

    /**
     * Append a ?v=<filemtime> cache-buster to a local asset path so a
     * deploy picks up changed JS/CSS instead of serving heuristic-cached
     * copies. External URLs and files that do not exist pass through
     * untouched. Bare relative paths are anchored to the site root —
     * pages at nested /web/* URLs would otherwise resolve them under
     * /web/ and 404.
     */
    public static function versionedSrc(string $src): string
    {
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*:#', $src) === 1) {
            return $src;
        }
        $rooted = str_starts_with($src, '/') ? $src : '/'.$src;
        if (str_contains($src, '?')) {
            return $rooted;
        }
        $mtime = self::assetMtime($rooted);
        if ($mtime === false) {
            return $rooted;
        }

        return $rooted.'?v='.$mtime;
    }

    public static function assetExists(string $src): bool
    {
        $rooted = str_starts_with($src, '/') ? $src : '/'.$src;

        return self::assetMtime($rooted) !== false;
    }

    private static function assetMtime(string $rooted): int|false
    {
        if (! array_key_exists($rooted, self::$mtimeCache)) {
            $path = public_path(ltrim($rooted, '/'));
            self::$mtimeCache[$rooted] = is_file($path) ? filemtime($path) : false;
        }

        return self::$mtimeCache[$rooted];
    }

    /**
     * Get the CSP nonce from the current request, or empty string if unavailable.
     */
    private static function cspNonce(): string
    {
        $request = app()->bound('request') ? app('request') : null;
        if ($request instanceof Request) {
            return Cast::toStr($request->attributes->get('csp_nonce', ''));
        }

        return '';
    }

    private static function appendJsCss(string $append, string $position, ?string $key = null): void
    {
        $state = self::state();
        $log = "position: $position, key: $key";
        if ($key === null) {
            $key = md5($append);
            $log .= ", md5 key: $key";
        }
        if ($position == 'header') {
            if (! isset($state->appendHeaders[$key])) {
                $state->appendHeaders[$key] = $append;
            } else {
                Logger::writeWithContext((string) "{$log}, [DUPLICATE]", (string) 'info', (bool) false);
            }
        } elseif ($position == 'footer') {
            if (! isset($state->appendFooters[$key])) {
                $state->appendFooters[$key] = $append;
            } else {
                Logger::writeWithContext((string) "{$log}, [DUPLICATE]", (string) 'info', (bool) false);
            }
        } else {
            throw new \InvalidArgumentException("Invalid position: $position");
        }
    }

    /**
     * Appended head assets as SafeHtml objects so templates can render
     * them via `{{ }}` without calling `SafeHtml::fromTrustedHtml` inline
     * (keeps the LegacyViewSurface baseline flat on modern layouts).
     *
     * @return list<SafeHtml>
     */
    public static function getAppendHeadersSafe(): array
    {
        return array_values(array_map(
            static fn (string $html): SafeHtml => SafeHtml::fromTrustedHtml($html),
            self::state()->appendHeaders,
        ));
    }

    /** @return list<SafeHtml> */
    public static function getAppendFootersSafe(): array
    {
        return array_values(array_map(
            static fn (string $html): SafeHtml => SafeHtml::fromTrustedHtml($html),
            self::state()->appendFooters,
        ));
    }

    public static function flush(): void
    {
        self::$mtimeCache = [];
        app()->forgetInstance(self::class);
    }
}
