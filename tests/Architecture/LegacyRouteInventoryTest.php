<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * Legacy URL inventory gate (wave-2, from the 2026-12 pre-release e2e):
 * the e2e harness hit silent 404s on legacy URLs (filelist.php, backup.php)
 * that upstream NexusPHP either had or never had — indistinguishable without
 * an inventory. For a tracker, link rot is user-facing damage: bookmarks,
 * forum posts and client-embedded URLs live for years.
 *
 * This test pins the routed legacy surface: removing a mapping fails CI
 * unless it is reclassified into DOCUMENTED_REMOVED with a reason, and
 * adding mappings is free. Count semantics follow ADR 0005: the routed
 * count may only grow; the removed list requires a justification string.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class LegacyRouteInventoryTest extends TestCase
{
    /**
     * Legacy script names confirmed absent, with the reason they are not
     * routed. Adding an entry is the documented-removal act; removing one
     * means the route came back (update the routed expectation instead).
     *
     * @var array<string, string>
     */
    private const DOCUMENTED_REMOVED = [
        'filelist' => 'file listing renders inside the torrent details page; upstream standalone script never reimplemented',
        'backup' => 'upstream database-backup tool not ported — backups are an ops concern (mysqldump/snapshots), not a web feature',
        'bonuslog' => 'replaced by the /web/bonus-log modern route',
    ];

    /** Minimum count of legacy script mappings across routes/legacy/*.php. */
    private const MIN_ROUTED_MAPPINGS = 150;

    public function test_documented_removed_scripts_are_not_silently_rerouted_or_resurrected(): void
    {
        $routesSource = '';
        foreach (glob(__DIR__.'/../../routes/legacy/*.php') ?: [] as $file) {
            $routesSource .= (string) file_get_contents($file);
        }

        foreach (self::DOCUMENTED_REMOVED as $script => $reason) {
            self::assertNotEmpty($reason, "documented removal '{$script}' must carry a reason");
            $pattern = "/get301\('\{$script}|Route::(?:get|post|match|any)\('\{$script}/";
            self::assertSame(
                0,
                preg_match($pattern, $routesSource),
                "'{$script}' is documented as removed but a route mapping exists — either document the resurrection or drop the entry",
            );
        }
    }

    public function test_routed_legacy_surface_does_not_shrink_silently(): void
    {
        $count = 0;
        foreach (glob(__DIR__.'/../../routes/legacy/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/get301\(|Route::(?:get|post|match|any)\(/', $source, $m);
            $count += count($m[0]);
        }

        self::assertGreaterThanOrEqual(
            self::MIN_ROUTED_MAPPINGS,
            $count,
            "legacy route mappings shrank to {$count} — a removal must be reclassified into DOCUMENTED_REMOVED with a reason instead of silently dropping",
        );
    }
}
