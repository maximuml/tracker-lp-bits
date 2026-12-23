<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Torrent;

use App\Support\Torrent\TechnicalInformation;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::PURE_UNIT)]
final class TechnicalInformationTest extends TestCase
{
    public function test_values_with_colons_are_kept(): void
    {
        // Audit5 N32: 16:9 aspect ratios and 1:30:00 durations used to
        // shatter into 3+ parts and drop out of the result entirely.
        $info = "Video\nFormat : 16:9\nDuration : 1:30:00\n";
        $arr = (new TechnicalInformation($info))->getMediaInfoArr($info);

        $this->assertSame('16:9', $arr['Video']['Format'] ?? null);
        $this->assertSame('1:30:00', $arr['Video']['Duration'] ?? null);
    }
}
