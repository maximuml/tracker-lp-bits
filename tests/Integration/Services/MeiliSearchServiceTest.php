<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Services\MeiliSearchService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Integration coverage for MeiliSearchService pure helpers: the
 * searchable/retrievable attribute whitelists that feed index creation
 * and document sync. Exists so mutation runs diffing this service have
 * a mapped test target (--map-source-class-to-test).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class MeiliSearchServiceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_searchable_attributes_always_include_name_and_url(): void
    {
        $service = app(MeiliSearchService::class);

        $attributes = $service->getSearchableAttributes();

        $this->assertContains('name', $attributes);
        $this->assertContains('url', $attributes);
    }

    public function test_searchable_attributes_include_descr_only_when_search_description_enabled(): void
    {
        $service = app(MeiliSearchService::class);

        DB::table('settings')->updateOrInsert(['name' => 'meilisearch.search_description'], ['value' => 'yes', 'autoload' => 1]);
        Settings::resetCache();
        $withDescr = $service->getSearchableAttributes();

        DB::table('settings')->updateOrInsert(['name' => 'meilisearch.search_description'], ['value' => 'no', 'autoload' => 1]);
        Settings::resetCache();
        $withoutDescr = $service->getSearchableAttributes();

        $this->assertContains('descr', $withDescr);
        $this->assertNotContains('descr', $withoutDescr);
    }

    public function test_attributes_to_retrieve_are_wildcard_outside_production(): void
    {
        $service = app(MeiliSearchService::class);

        // The test environment is never production — the wildcard branch
        // is the stable one here; the production branch returns ['id'].
        $this->assertSame(['*'], $service->getAttributesToRetrieve());
    }
}
