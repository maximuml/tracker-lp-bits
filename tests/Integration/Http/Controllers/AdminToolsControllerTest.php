<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Contracts\LocationServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Http\Controllers\AdminToolsController;
use App\Http\Requests\ClearCacheRequest;
use App\Http\Requests\LocationPostRequest;
use App\Http\Requests\UserBanLogRequest;
use App\Models\User;
use App\Repositories\UserModerationRepository;
use App\Support\CurrentUser;
use App\ViewModels\LocationPageViewModel;
use App\ViewModels\UserBanLogPageViewModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\Support\FakeLocationService;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class AdminToolsControllerTest extends TestCase
{
    use MakesCurrentUser;

    private FakeLocationService $locationService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupMinimalLang();
        $this->locationService = new FakeLocationService;
        app()->instance(LocationServiceInterface::class, $this->locationService);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_user_ban_log_redirects_guest_to_user_ban_log(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/user-ban-log', 'GET');
        app()->instance('request', $request);

        $response = $controller->userBanLog($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/user-ban-log', $response->getTargetUrl());
    }

    public function test_user_ban_log_redirects_guest_preserving_query_string(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/user-ban-log', 'GET', ['q' => 'spam']);
        app()->instance('request', $request);

        $response = $controller->userBanLog($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/user-ban-log?q=spam', $response->getTargetUrl());
    }

    public function test_user_ban_log_denies_regular_user(): void
    {
        $this->mockCurrentUser(['id' => 1, 'username' => 'u', 'class' => 1]);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/user-ban-log', 'GET');
        app()->instance('request', $request);

        $response = $controller->userBanLog($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_user_ban_log_submit_denies_regular_user(): void
    {
        $this->mockCurrentUser(['id' => 1, 'username' => 'u', 'class' => 1]);

        $controller = app(AdminToolsController::class);
        $request = UserBanLogRequest::create('/admin/user-ban-log', 'POST');
        app()->instance('request', $request);

        $response = $controller->userBanLogSubmit($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_user_ban_log_passes_raw_search_term_to_repository(): void
    {
        /** @var User $user */
        $user = User::factory()->class(\constant('UC_MODERATOR'))->create();
        $this->actingAs($user);
        app(CurrentUser::class)->set($user->toLegacyArray());
        app()->instance(ActorContext::class, ActorContext::fromAuth($user));

        $repository = Mockery::mock(UserModerationRepository::class);
        $repository->shouldReceive('countBanLogs')->once()->with('a&b')->andReturn(0);
        $repository->shouldReceive('listBanLogs')->once()->with('a&b', 0, 50)->andReturn(new Collection);
        app()->instance(UserModerationRepository::class, $repository);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/user-ban-log', 'GET', ['q' => 'a&b']);
        app()->instance('request', $request);

        $response = $controller->userBanLog($request);

        $this->assertInstanceOf(View::class, $response);
    }

    public function test_clear_cache_denies_access_for_guest(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/clearcache', 'GET');
        app()->instance('request', $request);

        $response = $controller->clearCache($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_testip_denies_access_for_guest(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/testip', 'GET');
        app()->instance('request', $request);

        $response = $controller->testip($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_location_denies_access_for_guest(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/location', 'GET');
        app()->instance('request', $request);

        $response = $controller->location($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Access denied', (string) $response->getContent());
    }

    public function test_location_submit_creates_location_from_post_body(): void
    {
        $this->loginAsSysop();

        $controller = app(AdminToolsController::class);
        $request = LocationPostRequest::create('/web/system/location', 'POST', [
            'add' => 'true',
            'name' => 'HQ',
            'flagpic' => 'hq.gif',
            'location_main' => 'Main',
            'location_sub' => 'Sub',
            'start_ip' => '10.0.0.1',
            'end_ip' => '10.0.0.10',
            'theory_upspeed' => '100',
            'practical_upspeed' => '90',
            'theory_downspeed' => '200',
            'practical_downspeed' => '180',
        ]);
        app()->instance('request', $request);

        $response = $controller->locationSubmit($request);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $calls = $this->locationService->calls();
        $this->assertCount(1, $calls);
        $this->assertSame('createLocation', $calls[0]['method']);
        $this->assertSame([
            'name' => 'HQ',
            'flagpic' => 'hq.gif',
            'location_main' => 'Main',
            'location_sub' => 'Sub',
            'start_ip' => '10.0.0.1',
            'end_ip' => '10.0.0.10',
            'theory_upspeed' => '100',
            'practical_upspeed' => '90',
            'theory_downspeed' => '200',
            'practical_downspeed' => '180',
        ], $calls[0]['data'] ?? null);
    }

    public function test_location_submit_ignores_query_string_fields(): void
    {
        $this->loginAsSysop();

        $controller = app(AdminToolsController::class);
        $request = LocationPostRequest::create(
            '/web/system/location?add=true&name=QueryName&start_ip=10.0.0.1&end_ip=10.0.0.10',
            'POST',
        );
        app()->instance('request', $request);

        $response = $controller->locationSubmit($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
        $this->assertSame([], $this->locationService->calls());
    }

    public function test_location_submit_deletes_location_from_post_body(): void
    {
        $this->loginAsSysop();
        $id = 123;

        $controller = app(AdminToolsController::class);
        $request = LocationPostRequest::create('/web/system/location', 'POST', [
            'sure' => 'yes',
            'delid' => $id,
        ]);
        app()->instance('request', $request);

        $response = $controller->locationSubmit($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Location successfully removed', (string) $response->getContent());
        $this->assertSame([
            ['method' => 'deleteLocation', 'id' => $id],
        ], $this->locationService->calls());
    }

    public function test_location_submit_updates_location_from_post_body(): void
    {
        $this->loginAsSysop();
        $id = 456;

        $controller = app(AdminToolsController::class);
        $request = LocationPostRequest::create('/web/system/location', 'POST', [
            'edited' => '1',
            'id' => $id,
            'name' => 'NewName',
            'flagpic' => 'new.gif',
            'location_main' => 'NewMain',
            'location_sub' => 'NewSub',
            'start_ip' => '10.3.0.1',
            'end_ip' => '10.3.0.10',
            'theory_upspeed' => '1',
            'practical_upspeed' => '1',
            'theory_downspeed' => '1',
            'practical_downspeed' => '1',
        ]);
        app()->instance('request', $request);

        $response = $controller->locationSubmit($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Location has been edited', (string) $response->getContent());
        $calls = $this->locationService->calls();
        $this->assertCount(1, $calls);
        $this->assertSame('updateLocation', $calls[0]['method']);
        $this->assertSame($id, $calls[0]['id'] ?? null);
        $this->assertSame([
            'name' => 'NewName',
            'flagpic' => 'new.gif',
            'location_main' => 'NewMain',
            'location_sub' => 'NewSub',
            'start_ip' => '10.3.0.1',
            'end_ip' => '10.3.0.10',
            'theory_upspeed' => '1',
            'practical_upspeed' => '1',
            'theory_downspeed' => '1',
            'practical_downspeed' => '1',
        ], $calls[0]['data'] ?? null);
    }

    public function test_user_ban_log_denies_authenticated_user_below_moderator_class(): void
    {
        $this->loginAsClass(\constant('UC_MODERATOR') - 1);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/user-ban-log', 'GET');
        app()->instance('request', $request);

        $response = $controller->userBanLog($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_user_ban_log_moderator_receives_all_header_columns(): void
    {
        $this->loginAsClass(\constant('UC_MODERATOR'));

        $repository = Mockery::mock(UserModerationRepository::class);
        $repository->shouldReceive('countBanLogs')->once()->andReturn(0);
        $repository->shouldReceive('listBanLogs')->once()->andReturn(new Collection);
        app()->instance(UserModerationRepository::class, $repository);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/user-ban-log', 'GET');
        app()->instance('request', $request);

        $response = $controller->userBanLog($request);

        $this->assertInstanceOf(View::class, $response);
        $vm = $response->getData()['vm'] ?? null;
        $this->assertInstanceOf(UserBanLogPageViewModel::class, $vm);
        $this->assertSame(
            ['id', 'uid', 'username', 'reason', 'created_at'],
            array_keys($vm->header),
        );
    }

    public function test_user_ban_log_casts_integer_search_input_to_string(): void
    {
        $this->loginAsClass(\constant('UC_MODERATOR'));

        $repository = Mockery::mock(UserModerationRepository::class);
        $repository->shouldReceive('countBanLogs')->once()
            ->withArgs(fn ($q) => $q === '123' && \is_string($q))
            ->andReturn(0);
        $repository->shouldReceive('listBanLogs')->once()
            ->withArgs(fn ($q) => $q === '123' && \is_string($q))
            ->andReturn(new Collection);
        app()->instance(UserModerationRepository::class, $repository);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/user-ban-log', 'GET', ['q' => 123]);
        app()->instance('request', $request);

        $response = $controller->userBanLog($request);

        $this->assertInstanceOf(View::class, $response);
    }

    public function test_clear_cache_denies_authenticated_user_below_moderator_class(): void
    {
        $this->loginAsClass(\constant('UC_MODERATOR') - 1);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/clearcache', 'GET');
        app()->instance('request', $request);

        $response = $controller->clearCache($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_clear_cache_allows_moderator_class(): void
    {
        $this->loginAsClass(\constant('UC_MODERATOR'));

        $controller = app(AdminToolsController::class);
        $request = Request::create('/clearcache', 'GET');
        app()->instance('request', $request);

        $response = $controller->clearCache($request);

        $this->assertInstanceOf(View::class, $response);
    }

    public function test_clear_cache_submit_denies_authenticated_user_below_moderator_class(): void
    {
        $this->loginAsClass(\constant('UC_MODERATOR') - 1);

        $controller = app(AdminToolsController::class);
        $request = ClearCacheRequest::create('/clearcache', 'POST', ['cachename' => 'x']);
        app()->instance('request', $request);

        $response = $controller->clearCacheSubmit($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_clear_cache_submit_allows_moderator_class(): void
    {
        $this->loginAsClass(\constant('UC_MODERATOR'));

        $controller = app(AdminToolsController::class);
        $request = ClearCacheRequest::create('/clearcache', 'POST', ['cachename' => 'some_cache']);
        app()->instance('request', $request);

        $response = $controller->clearCacheSubmit($request);

        $this->assertNotInstanceOf(Response::class, $response);
    }

    public function test_location_denies_authenticated_user_below_sysop_class(): void
    {
        $this->loginAsClass(\constant('UC_SYSOP') - 1);

        $controller = app(AdminToolsController::class);
        $request = Request::create('/location', 'GET');
        app()->instance('request', $request);

        $response = $controller->location($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Access denied', (string) $response->getContent());
    }

    public function test_location_get_delete_attempt_with_sure_is_denied(): void
    {
        $this->loginAsSysop();

        $controller = app(AdminToolsController::class);
        $request = Request::create('/location', 'GET', ['sure' => 'yes', 'delid' => 5]);
        app()->instance('request', $request);

        $response = $controller->location($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_location_list_has_no_success_state_by_default(): void
    {
        $this->loginAsSysop();

        $controller = app(AdminToolsController::class);
        $request = Request::create('/location', 'GET');
        app()->instance('request', $request);

        $response = $controller->location($request);

        $this->assertInstanceOf(View::class, $response);
        $vm = $response->getData()['vm'] ?? null;
        $this->assertInstanceOf(LocationPageViewModel::class, $vm);
        $this->assertFalse($vm->success);
    }

    public function test_location_range_filter_uses_query_params(): void
    {
        $this->loginAsSysop();

        $controller = app(AdminToolsController::class);
        $request = Request::create('/location', 'GET', [
            'check_range' => 'true',
            'range_start_ip' => '10.0.0.1',
            'range_end_ip' => '10.0.0.10',
        ]);
        app()->instance('request', $request);

        $response = $controller->location($request);

        $this->assertInstanceOf(View::class, $response);
        $vm = $response->getData()['vm'] ?? null;
        $this->assertInstanceOf(LocationPageViewModel::class, $vm);
        $this->assertTrue($vm->hasRangeFilter);
        $this->assertSame('10.0.0.1', $vm->rangeStartIp);
        $this->assertSame('10.0.0.10', $vm->rangeEndIp);
    }

    public function test_location_range_filter_casts_numeric_params_to_string(): void
    {
        $this->loginAsSysop();

        $controller = app(AdminToolsController::class);
        $request = Request::create('/location', 'GET', [
            'check_range' => 'true',
            'range_start_ip' => 167772161,
            'range_end_ip' => 167772170,
        ]);
        app()->instance('request', $request);

        $response = $controller->location($request);

        $this->assertInstanceOf(View::class, $response);
    }

    private function loginAsClass(int $class): void
    {
        /** @var User $user */
        $user = User::factory()->class($class)->create();
        $this->actingAs($user);
        app(CurrentUser::class)->set($user->toLegacyArray());
        app()->instance(ActorContext::class, ActorContext::fromAuth($user));
    }

    private function loginAsSysop(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        app(CurrentUser::class)->set($user->toLegacyArray());
        app()->instance(ActorContext::class, ActorContext::fromAuth($user));
    }

    /**
     * Bind a partial mock of CurrentUser that returns the given user array.
     *
     * @param  array<string, mixed>|null  $user
     */
    private function mockCurrentUser(?array $user): void
    {
        $real = new CurrentUser;
        $real->set($user);
        app()->instance(CurrentUser::class, $real);
        $this->app->instance(
            ActorContext::class,
            $user === null
                ? $this->actor([])
                : $this->actor(array_merge(['id' => 1, 'username' => 'testuser'], $user)),
        );
    }

    /**
     * Set up minimal language strings so abortResponse's stdhead()
     * can render for guest users (no authenticated user block).
     */
    private function setupMinimalLang(): void {}
}
