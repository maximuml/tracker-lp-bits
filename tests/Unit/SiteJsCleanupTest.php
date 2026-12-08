<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::PURE_UNIT)]
final class SiteJsCleanupTest extends TestCase
{
    public function test_site_js_does_not_define_global_dollar_or_ie8_presto_shims(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/public/js/site.js');
        $this->assertIsString($source);

        $this->assertDoesNotMatchRegularExpression('/\bfunction\s+\$\s*\(/', $source);
        $this->assertStringNotContainsString('attachEvent', $source);
        $this->assertStringNotContainsString('presto', strtolower($source));
    }
}
