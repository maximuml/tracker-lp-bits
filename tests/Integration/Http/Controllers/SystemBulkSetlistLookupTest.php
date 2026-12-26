<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Contracts\Repositories\ToolRepositoryInterface;
use App\Http\Controllers\SystemBulkController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkSetlistLookupTest extends SystemBulkControllerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The endpoint is gated on the individual upload permission — the
        // class ladder does not grant it by itself — so the lookup tests
        // need it in the permission set the base class mocks to empty.
        /** @var ToolRepositoryInterface&MockInterface $repo */
        $repo = \Mockery::mock(ToolRepositoryInterface::class);
        $repo->shouldReceive('listUserAllPermissions')->andReturn(['upload' => 1]);
        app()->instance(ToolRepositoryInterface::class, $repo);
    }

    // ─── setlistLookup ────────────────────────────────────────────────

    public function test_setlist_lookup_requires_input(): void
    {
        $this->loginAsSysop();

        $controller = app(SystemBulkController::class);
        $request = Request::create('/setlist-lookup', 'POST');
        app()->instance('request', $request);

        $response = $controller->setlistLookup($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertFalse($response->getData(true)['success']);
        $this->assertStringContainsString('required', $response->getData(true)['error']);
    }

    public function test_setlist_lookup_rejects_non_setlist_host(): void
    {
        $this->loginAsSysop();

        $controller = app(SystemBulkController::class);
        $request = Request::create('/setlist-lookup', 'POST', ['url' => 'https://evil.example.com/setlist/1']);
        app()->instance('request', $request);

        $response = $controller->setlistLookup($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertFalse($response->getData(true)['success']);
        $this->assertStringContainsString('setlist.fm', $response->getData(true)['error']);
    }

    public function test_setlist_lookup_whitespace_only_url_is_required_error(): void
    {
        $this->loginAsSysop();

        $controller = app(SystemBulkController::class);
        $request = Request::create('/setlist-lookup', 'POST', ['url' => '   ']);
        app()->instance('request', $request);

        $response = $controller->setlistLookup($request);

        $this->assertFalse($response->getData(true)['success']);
        $this->assertStringContainsString('required', $response->getData(true)['error']);
    }

    public function test_setlist_lookup_whitespace_only_name_is_required_error(): void
    {
        $this->loginAsSysop();

        $controller = app(SystemBulkController::class);
        $request = Request::create('/setlist-lookup', 'POST', ['name' => '   ']);
        app()->instance('request', $request);

        $response = $controller->setlistLookup($request);

        $this->assertFalse($response->getData(true)['success']);
        $this->assertStringContainsString('required', $response->getData(true)['error']);
    }

    public function test_setlist_lookup_valid_host_passes_validation(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $this->loginAsSysop();

        $controller = app(SystemBulkController::class);
        $request = Request::create('/setlist-lookup', 'POST', ['url' => 'https://www.setlist.fm/setlist/abc123']);
        app()->instance('request', $request);

        $response = $controller->setlistLookup($request);

        $this->assertSame('Could not fetch setlist page.', $response->getData(true)['error']);
    }

    public function test_setlist_lookup_uppercase_host_passes_validation(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $this->loginAsSysop();

        $controller = app(SystemBulkController::class);
        $request = Request::create('/setlist-lookup', 'POST', ['url' => 'https://WWW.SETLIST.FM/setlist/abc123']);
        app()->instance('request', $request);

        $response = $controller->setlistLookup($request);

        $this->assertSame('Could not fetch setlist page.', $response->getData(true)['error']);
    }

    public function test_setlist_lookup_invalid_host_returns_exact_allowed_error(): void
    {
        $this->loginAsSysop();

        $controller = app(SystemBulkController::class);
        $request = Request::create('/setlist-lookup', 'POST', ['url' => 'https://evil.example.com/setlist/1']);
        app()->instance('request', $request);

        $response = $controller->setlistLookup($request);

        $this->assertSame('Only setlist.fm URLs are allowed.', $response->getData(true)['error']);
    }
}
