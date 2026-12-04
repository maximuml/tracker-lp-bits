<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * Countdown ratchet on bare SafeHtml::fromTrustedHtml() call sites
 * (wave-3, 2026-12 audit): fromTrustedHtml performs NO sanitisation, and
 * its 55+ sites were audited by hand because the type carries no provenance.
 * New provenance-typed factories — fromRenderedContent() for bbcode/parser
 * output, fromStaffHtml() for staff-authored HTML — document WHY a string
 * is trusted at the call site.
 *
 * ADR 0005 semantics: the bare-factory count may only shrink. New trust
 * requirements must use a provenance factory or justify a bare call here.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class SafeHtmlTrustedRatchetTest extends TestCase
{
    private const MAX_BARE_TRUSTED_CALLS = 37;

    public function test_bare_from_trusted_html_calls_only_decrease(): void
    {
        $count = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(__DIR__.'/../../app', \RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            if (str_ends_with($file->getPathname(), 'Support/Html/SafeHtml.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/fromTrustedHtml\(/', $source, $m);
            $count += count($m[0]);
        }

        self::assertLessThanOrEqual(
            self::MAX_BARE_TRUSTED_CALLS,
            $count,
            "bare fromTrustedHtml() grew to {$count} — use SafeHtml::fromRenderedContent() (bbcode output) or fromStaffHtml() (staff content) so trust provenance is visible; lower the baseline when migrating existing sites",
        );
    }
}
