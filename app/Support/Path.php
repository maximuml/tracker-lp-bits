<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Filesystem-path helpers extracted from `include/functions.php`.
 *
 * Phase 5 of the legacy migration.
 * Backs the legacy `getFullDirectory($dir)` and `make_folder($pre, $name)`
 * which both consult the global `ROOT_PATH` constant. The typed API
 * takes `$rootPath` as an explicit parameter so the legacy proxies are
 * the only place that has to know about the constant — that makes the
 * helpers trivially unit-testable against a `sys_get_temp_dir()`-style
 * sandbox.
 *
 * Legacy quirks preserved bit-for-bit:
 *  - `resolve()` returns the input verbatim when it points at an
 *    existing FILE, prepends `$rootPath` when it's not already a
 *    directory, then `realpath()`s the result iff the prepended path
 *    is a directory. When `realpath()` would return `false` (only
 *    possible under race conditions, since we already checked
 *    `is_dir()`), the non-prepended path is returned instead — the
 *    legacy returned `false` here, which silently turned into `""`
 *    at every string-concat call site. The fallback to `$dir`
 *    avoids that footgun without surprising any current caller
 *    (none of them rely on `false`).
 *  - `makeFolder()` builds `$rootPath . ltrim($prefix . $name, './')`
 *    — note `ltrim` with the mask `./` strips ANY mix of `.` and `/`
 *    characters from the left, so `./cache/foo`, `/cache/foo`, and
 *    `.../cache/foo` all collapse to `cache/foo`. That's pinned by a
 *    test. The directory is created with mode `0777` recursively;
 *    the path is always returned even if `mkdir` failed (also legacy).
 *    `do_log()` from the original `make_folder` is kept in the proxy
 *    rather than the typed helper — logging is not a path concern.
 */
final class Path
{
    public static function resolve(string $dir, string $rootPath): string
    {
        $rootPath = rtrim($rootPath, '/').'/';

        // Treat an empty segment as the root directory itself.
        if ($dir === '') {
            $dir = $rootPath;
        } elseif (! self::isAbsolutePath($dir)) {
            $dir = $rootPath.$dir;
        }

        if (is_file($dir) && file_exists($dir)) {
            return $dir;
        }
        if (is_dir($dir)) {
            $real = realpath($dir);
            if ($real !== false) {
                return $real;
            }
        }

        return $dir;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || (strlen($path) > 1 && $path[1] === ':');
    }

    public static function makeFolder(string $prefix, string $folderName, string $rootPath): string
    {
        // ltrim only strips *leading* dots/slashes — reject embedded traversal
        // segments so a caller-supplied folderName can't escape rootPath.
        foreach (explode('/', $folderName) as $segment) {
            if ($segment === '..') {
                throw new \InvalidArgumentException("Invalid folder name: {$folderName}");
            }
        }
        $path = $rootPath.ltrim($prefix.$folderName, './');
        if (! is_dir($path)) {
            mkdir($path, 0777, true);
        }

        return $path;
    }
}
