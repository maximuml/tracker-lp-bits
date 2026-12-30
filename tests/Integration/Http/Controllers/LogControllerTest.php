<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\DTOs\Auth\ActorContext;
use App\Enums\UserClass;
use App\Http\Controllers\LogController;
use App\Http\Requests\ChronicleAddRequest;
use App\Http\Requests\ChronicleDeleteRequest;
use App\Http\Requests\ChronicleUpdateRequest;
use App\Http\Requests\PollDeleteRequest;
use App\Models\User;
use App\Repositories\LogRepository;
use App\Repositories\ToolRepository;
use App\Support\Cache\NexusCache;
use App\Support\CurrentUser;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class LogControllerTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    protected function setUp(): void
    {
        parent::setUp();
        Permissions::resetState();
        Cache::flush();
        $this->setupLegacyEnvironment();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_legacy_denies_access_for_guest(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET');
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_legacy_denies_access_for_guest_with_chronicle_action(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET', ['action' => 'chronicle']);
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_legacy_denies_access_for_guest_with_poll_action(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET', ['action' => 'poll']);
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_legacy_returns_invalid_action_for_staffleader(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET', ['action' => 'invalid']);
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid Action', (string) $response->getContent());
    }

    public function test_chronicle_add_redirects_for_staffleader(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        /** @var LogRepository&MockInterface $logRepository */
        $logRepository = Mockery::mock(LogRepository::class);
        $logRepository->shouldReceive('addChronicle')->once()->with($user->id, 'test entry');
        app()->instance(LogRepository::class, $logRepository);

        $controller = app(LogController::class);
        $request = ChronicleAddRequest::create('/web/log/chronicle/add', 'POST', [
            'txt' => 'test entry',
        ]);
        app()->instance('request', $request);

        $response = $controller->chronicleAddPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/log?action=chronicle', $response->getTargetUrl());
    }

    public function test_chronicle_search_passes_ampersand_needle_raw_to_repository(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        // Before the input-layer fix the needle arrived as `a&amp;b` —
        // the LIKE query could never match a row containing `a&b`.
        /** @var LogRepository&MockInterface $logRepository */
        $logRepository = Mockery::mock(LogRepository::class);
        $logRepository->shouldReceive('countChronicle')->once()->with('a&b')->andReturn(1);
        $logRepository->shouldReceive('getChronicle')->once()->with('a&b', 0, 50)->andReturn([]);
        app()->instance(LogRepository::class, $logRepository);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET', ['action' => 'chronicle', 'query' => 'a&b']);
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(View::class, $response);
    }

    public function test_chronicle_add_with_empty_txt_still_redirects(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        /** @var LogRepository&MockInterface $logRepository */
        $logRepository = Mockery::mock(LogRepository::class);
        $logRepository->shouldNotReceive('addChronicle');
        app()->instance(LogRepository::class, $logRepository);

        $controller = app(LogController::class);
        $request = ChronicleAddRequest::create('/web/log/chronicle/add', 'POST', [
            'txt' => '',
        ]);
        app()->instance('request', $request);

        $response = $controller->chronicleAddPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/log?action=chronicle', $response->getTargetUrl());
    }

    public function test_chronicle_update_with_zero_id_redirects(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        /** @var LogRepository&MockInterface $logRepository */
        $logRepository = Mockery::mock(LogRepository::class);
        $logRepository->shouldNotReceive('updateChronicle');
        app()->instance(LogRepository::class, $logRepository);

        $controller = app(LogController::class);
        $request = ChronicleUpdateRequest::create('/web/log/chronicle/update', 'POST', [
            'id' => 0,
            'txt' => 'updated text',
        ]);
        app()->instance('request', $request);

        $response = $controller->chronicleUpdatePost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/log?action=chronicle', $response->getTargetUrl());
    }

    public function test_chronicle_del_with_zero_id_redirects(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        /** @var LogRepository&MockInterface $logRepository */
        $logRepository = Mockery::mock(LogRepository::class);
        $logRepository->shouldNotReceive('deleteChronicle');
        app()->instance(LogRepository::class, $logRepository);

        $controller = app(LogController::class);
        $request = ChronicleDeleteRequest::create('/web/log/chronicle/delete', 'POST', [
            'id' => 0,
        ]);
        app()->instance('request', $request);

        $response = $controller->chronicleDeletePost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/log?action=chronicle', $response->getTargetUrl());
    }

    public function test_poll_delete_get_shows_confirmation_form(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET', [
            'action' => 'poll',
            'do' => 'delete',
            'pollid' => 1,
        ]);
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('form', (string) $response->getContent());
        $this->assertStringContainsString('pollid=1', (string) $response->getContent());
    }

    public function test_poll_delete_post_without_sure_returns_error(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        $controller = app(LogController::class);
        $request = PollDeleteRequest::create('/web/log/poll/delete', 'POST', [
            'pollid' => 1,
            'sure' => 0,
        ]);
        app()->instance('request', $request);

        $response = $controller->pollDeletePost($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Back off', (string) $response->getContent());
    }

    public function test_poll_delete_with_zero_pollid_returns_error(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET', [
            'action' => 'poll',
            'do' => 'delete',
            'pollid' => 0,
        ]);
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid poll ID', (string) $response->getContent());
    }

    public function test_poll_delete_get_without_poll_manage_permission_returns_error(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::ADMINISTRATOR->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::ADMINISTRATOR->value);

        /** @var ToolRepository&MockInterface $toolRepository */
        $toolRepository = Mockery::mock(ToolRepository::class);
        $toolRepository->shouldReceive('listUserAllPermissions')->andReturn(['log' => true]);
        app()->instance(ToolRepository::class, $toolRepository);

        $controller = app(LogController::class);
        $request = Request::create('/log', 'GET', [
            'action' => 'poll',
            'do' => 'delete',
            'pollid' => 1,
        ]);
        app()->instance('request', $request);

        $response = $controller->legacy($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Back off', (string) $response->getContent());
    }

    public function test_legacy_post_redirects_chronicle_mutations_to_rest_endpoints(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        $controller = app(LogController::class);

        foreach (['add' => 'add', 'update' => 'update', 'del' => 'delete'] as $do => $verb) {
            $request = Request::create('/log', 'POST', [
                'action' => 'chronicle',
                'do' => $do,
            ]);
            app()->instance('request', $request);

            $response = $controller->legacyPost($request);

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertSame(308, $response->getStatusCode());
            $this->assertStringEndsWith('/web/log/chronicle/'.$verb, $response->getTargetUrl());
        }
    }

    public function test_legacy_post_redirects_poll_delete_to_rest_endpoint(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::STAFFLEADER->value]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        $controller = app(LogController::class);
        $request = Request::create('/log?action=poll&do=delete&pollid=7', 'POST', ['sure' => 1]);
        app()->instance('request', $request);

        $response = $controller->legacyPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(308, $response->getStatusCode());
        $this->assertStringStartsWith('http://localhost/web/log/poll/delete?', $response->getTargetUrl());
        $this->assertStringContainsString('pollid=7', $response->getTargetUrl());
    }

    /**
     * Set up the legacy environment: bind NexusCache to null so that
     * abortResponse() can render without Redis.
     */
    private function setupLegacyEnvironment(): void
    {

        app()->bind(NexusCache::class, fn () => null);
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
     * Bind a partial mock of CurrentUser with a full user array containing
     * properly typed fields needed by PageRenderer::header().
     */
    private function mockCurrentUserWithDefaults(int $userId, int $class): void
    {
        $this->mockCurrentUser([
            'id' => $userId,
            'class' => $class,
            'username' => 'admin',
            'seedbonus' => 0.0,
            'uploaded' => 0,
            'downloaded' => 0,
            'invites' => 0,
            'seedtime' => 0,
            'leechtime' => 0,
            'enabled' => true,
            'status' => 1,
            'last_access' => date('Y-m-d H:i:s'),
            'added' => date('Y-m-d H:i:s'),
            'stylesheet' => 1,
            'fontsize' => '',
            'showclienterror' => false,
            'attendance_card' => 0,
            'last_home' => null,
            'passkey' => 'test',
            'auth_key' => 'test',
            'privacy' => 1,
            'noad' => false,
            'downloadpos' => true,
            'donor' => false,
            'donoruntil' => null,
            'leechwarn' => false,
            'parked' => false,
            'avatar' => '',
            'title' => '',
            'lang' => 'en',
            'seed_points' => 0,
            'seed_points_per_hour' => 0,
            'page' => 1,
            'support' => false,
            'picker' => false,
            'vip_added' => false,
            'vip_until' => null,
            'clientselect' => '',
            'last_login' => null,
            'last_pm' => null,
            'last_staffmsg' => null,
            'last_comment' => null,
            'last_post' => null,
            'lastwarned' => null,
            'last_browse' => null,
            'last_music' => null,
            'last_catchup' => null,
            'warneduntil' => null,
            'noaduntil' => null,
            'leechwarnuntil' => null,
            'gender' => '',
            'charity' => 0.0,
            'invited_by' => 0,
            'last_offer' => null,
            'forum_access' => null,
            'appendnew' => false,
            'appendpicked' => false,
            'appendsticky' => false,
            'avatars' => true,
            'bmicon' => false,
            'commentpm' => false,
            'deletepms' => false,
            'dlicon' => false,
            'forumpost' => true,
            'savepms' => false,
            'signatures' => true,
            'showcomment' => true,
            'showcomnum' => true,
            'showdescription' => true,
            'showimdb' => true,
            'showlastcom' => true,
            'showlastpost' => true,
            'shownfo' => true,
            'showsmalldescr' => true,
            'uploadpos' => true,
            'timetype' => 1,
            'editsecret' => '',
            'secret' => '',
            'passhash' => '',
            'passhash_algo' => '',
            'email' => 'admin@example.com',
        ]);
    }
}
