<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\DTOs\Auth\ActorContext;
use App\Enums\UserClass;
use App\Exceptions\UploadValidationException;
use App\Models\Category;
use App\Models\User;
use App\Services\UploadMetadataService;
use App\Support\Permissions;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Pins UploadMetadataService request readers — price, hit-and-run,
 * cover extraction and approval-status defaults.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UploadMetadataServiceTest extends TestCase
{
    use DatabaseTransactions;

    private UploadMetadataService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(UploadMetadataService::class);
    }

    public function test_get_price_defaults_to_zero(): void
    {
        $request = Request::create('/takeupload', 'POST');

        $this->assertSame(0, $this->service->getPrice($request));
    }

    public function test_get_price_rejects_non_numeric(): void
    {
        $request = Request::create('/takeupload', 'POST', ['price' => 'abc']);

        try {
            $this->service->getPrice($request);
            $this->fail('expected UploadValidationException');
        } catch (UploadValidationException $e) {
            $this->assertSame('price', $e->field());
        }
    }

    public function test_get_hit_and_run_defaults_to_zero(): void
    {
        /** @var Category $category */
        $category = Category::query()->first() ?? new Category(['mode' => 0]);
        $request = Request::create('/takeupload', 'POST');

        $this->assertSame(0, $this->service->getHitAndRun($request, $category));
    }

    public function test_get_hit_and_run_rejects_invalid_value(): void
    {
        /** @var Category $category */
        $category = Category::query()->first() ?? new Category(['mode' => 0]);
        $request = Request::create('/takeupload', 'POST', ['hr' => 7]);

        try {
            $this->service->getHitAndRun($request, $category);
            $this->fail('expected UploadValidationException');
        } catch (UploadValidationException $e) {
            $this->assertSame('hr', $e->field());
        }
    }

    public function test_get_cover_empty_when_no_description(): void
    {
        $request = Request::create('/takeupload', 'POST');

        $this->assertSame('', $this->service->getCover($request));
    }

    public function test_get_approval_status_defaults_to_none_for_guest(): void
    {
        $request = Request::create('/takeupload', 'POST');

        $this->assertSame(0, $this->service->getApprovalStatus($request));
    }

    public function test_zero_offer_skip_threshold_allows_direct_upload_for_everyone(): void
    {
        [$category, $request] = $this->prepareUploadGateScenario('0');

        $result = $this->service->getSubCategoriesAndTags($request, $category);

        $this->assertArrayHasKey('subCategories', $result);
    }

    public function test_positive_offer_skip_threshold_denies_user_below_threshold(): void
    {
        [$category, $request] = $this->prepareUploadGateScenario('5');

        try {
            $this->service->getSubCategoriesAndTags($request, $category);
            $this->fail('expected UploadValidationException');
        } catch (UploadValidationException $e) {
            $this->assertStringContainsString('upload freely', $e->getMessage());
        }
    }

    /** @return array{Category, Request} */
    private function prepareUploadGateScenario(string $threshold): array
    {
        /** @var Category $category */
        $category = Category::query()->firstOrFail();
        Settings::saveBatch('main', [
            'offer_skip_approved_count' => $threshold,
            'browsecat' => (string) $category->mode,
            'sptime' => 'no',
        ]);
        Settings::saveBatch('authority', ['upload' => (string) UserClass::SYSOP->value]);
        Settings::resetCache();
        Permissions::resetState();

        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::USER->value]);
        $this->app->instance(ActorContext::class, new ActorContext(
            id: (int) $user->getKey(),
            username: (string) $user->getAttribute('username'),
            class: UserClass::USER,
            locale: 'en',
            stylesheet: 0,
            page: 0,
            passkey: null,
            permissions: [],
            user: $user,
        ));

        return [$category, Request::create('/takeupload', 'POST')];
    }
}
