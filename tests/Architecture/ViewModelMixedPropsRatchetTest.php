<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * Mixed-props countdown ratchet (wave-2, from the 2026-12 per-case audit):
 * 102 `public (readonly) mixed` properties in app/ViewModels are migration
 * transport debt — verified bug-free case by case, but every narrowing to
 * a real union type is permanent type-safety progress. ADR 0005 semantics:
 * the count may only shrink. Each PR that narrows a prop must lower the
 * baseline by the number narrowed.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class ViewModelMixedPropsRatchetTest extends TestCase
{
    private const MAX_MIXED_PROPS = 102;

    public function test_mixed_viewmodel_props_only_decrease(): void
    {
        $count = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(__DIR__.'/../../app/ViewModels', \RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/public\s+(?:readonly\s+)?mixed\s+\$/', $source, $m);
            $count += count($m[0]);
        }

        self::assertLessThanOrEqual(
            self::MAX_MIXED_PROPS,
            $count,
            "mixed ViewModel props grew to {$count} — narrow new props to real types; when narrowing existing ones, lower MAX_MIXED_PROPS",
        );
    }
}
