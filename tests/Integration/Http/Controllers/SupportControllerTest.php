<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\DTOs\Auth\ActorContext;
use App\Http\Controllers\CompatRedirectController;
use App\Http\Controllers\SupportController;
use App\Http\Requests\ComplainNewRequest;
use App\Http\Requests\ComplainReplyRequest;
use App\Http\Requests\ComplainToggleRequest;
use App\Models\User;
use App\Repositories\ToolRepository;
use App\Services\Captcha\CaptchaManager;
use App\Support\Cache\NexusCache;
use App\Support\CurrentUser;
use App\Support\Permissions;
use App\ViewModels\ComplainsPageViewModel;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\Support\FakeCaptchaManager;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SupportControllerTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupLegacyEnvironment();
        Permissions::resetState();
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('complains')->delete();
        DB::table('complain_replies')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        $this->app->instance(CaptchaManager::class, new FakeCaptchaManager(true));
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_complains_allows_guest_on_compose(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(SupportController::class);
        $request = Request::create('/complains', 'GET');
        app()->instance('request', $request);

        $response = $controller->complains($request);

        $this->assertInstanceOf(View::class, $response);
        /** @var ComplainsPageViewModel $vm */
        $vm = $response->getData()['vm'];
        $this->assertSame('compose', $vm->mode);
    }

    public function test_complains_allows_guest_on_post_new(): void
    {
        $this->mockCurrentUser(null);

        User::factory()->create([
            'email' => 'test@example.com',
            'enabled' => false,
        ]);
        DB::table('regimages')->insert([
            'imagehash' => 'guestcaptcha',
            'imagestring' => 'abc123',
            'dateline' => time(),
        ]);

        $controller = app(SupportController::class);
        $request = ComplainNewRequest::create('/web/complains/new', 'POST', [
            'email' => 'test@example.com',
            'body' => 'Help',
            'imagehash' => 'guestcaptcha',
            'imagestring' => 'abc123',
        ]);
        app()->instance('request', $request);

        $response = $controller->complainNewPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('action=view', $response->getTargetUrl());
    }

    public function test_complains_guest_reply_requires_matching_uuid(): void
    {
        $complainId = $this->insertComplain(uuid: 'real-uuid-0000-0000-0000-00000000abc');
        $this->mockCurrentUser(null);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => $complainId,
            'uuid' => 'wrong-uuid',
            'body' => 'Guest reply',
        ]);
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_complains_guest_reply_redirects_with_matching_uuid(): void
    {
        $uuid = 'real-uuid-0000-0000-0000-00000000abc';
        $complainId = $this->insertComplain(uuid: $uuid);
        $this->mockCurrentUser(null);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => $complainId,
            'uuid' => $uuid,
            'body' => 'Guest reply',
        ]);
        $request->headers->set('referer', '/complains.php?action=view&id='.$uuid);
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/complains.php', $response->getTargetUrl());
    }

    public function test_guest_reply_external_referer_redirects_to_fallback(): void
    {
        // D-11 regression: an attacker-controlled Referer must not turn
        // the reply endpoint into an open redirect.
        $uuid = 'real-uuid-0000-0000-0000-00000000abd';
        $complainId = $this->insertComplain(uuid: $uuid);
        $this->mockCurrentUser(null);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => $complainId,
            'uuid' => $uuid,
            'body' => 'Guest reply',
        ]);
        $request->headers->set('referer', 'https://evil.example/phish');
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://localhost/web/complains', $response->getTargetUrl());
    }

    public function test_guest_reply_protocol_relative_referer_redirects_to_fallback(): void
    {
        $uuid = 'real-uuid-0000-0000-0000-00000000abe';
        $complainId = $this->insertComplain(uuid: $uuid);
        $this->mockCurrentUser(null);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => $complainId,
            'uuid' => $uuid,
            'body' => 'Guest reply',
        ]);
        $request->headers->set('referer', '//evil.example/phish');
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://localhost/web/complains', $response->getTargetUrl());
    }

    public function test_complains_denies_access_for_guest_on_post_reply_with_missing_data(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => 0,
            'body' => '',
        ]);
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('empty complain', (string) $response->getContent());
    }

    public function test_complains_denies_access_for_guest_on_post_toggle(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(SupportController::class);
        $request = ComplainToggleRequest::create('/web/complains/answered', 'POST', [
            'id' => 1,
        ]);
        app()->instance('request', $request);

        $response = $controller->complainAnsweredPost($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_complains_denies_access_for_guest_on_post_unknown_action(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(CompatRedirectController::class);
        $request = Request::create('/complains', 'POST', [
            'action' => 'unknown',
        ]);
        app()->instance('request', $request);

        $response = $controller->post($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_complains_reply_redirects_on_success(): void
    {
        $complainId = $this->insertComplain();

        /** @var User $user */
        $user = User::factory()->create(['class' => 14]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, 14);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => $complainId,
            'body' => 'Reply body',
        ]);
        $request->headers->set('referer', '/complains.php?action=view&id=abc');
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/complains.php', $response->getTargetUrl());
    }

    public function test_complains_reply_returns_error_when_not_found(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => 14]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, 14);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => 999,
            'body' => 'Reply body',
        ]);
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Complain not found', (string) $response->getContent());
    }

    public function test_complains_toggle_redirects_on_success(): void
    {
        $complainId = $this->insertComplain();

        /** @var User $user */
        $user = User::factory()->create(['class' => 14]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, 14);

        $controller = app(SupportController::class);
        $request = ComplainToggleRequest::create('/web/complains/answered', 'POST', [
            'id' => $complainId,
        ]);
        $request->headers->set('referer', '/complains.php?action=list');
        app()->instance('request', $request);

        $response = $controller->complainAnsweredPost($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/complains.php', $response->getTargetUrl());
    }

    public function test_complains_reply_rejects_missing_id(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => 14]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, 14);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => 0,
            'body' => 'Reply body',
        ]);
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('empty complain', (string) $response->getContent());
    }

    public function test_complains_reply_rejects_missing_body(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => 14]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, 14);

        $controller = app(SupportController::class);
        $request = ComplainReplyRequest::create('/web/complains/reply', 'POST', [
            'id' => 5,
            'body' => '',
        ]);
        app()->instance('request', $request);

        $response = $controller->complainReplyPost($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('empty complain', (string) $response->getContent());
    }

    public function test_complains_post_redirects_new_to_rest_endpoint(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(CompatRedirectController::class);
        $request = Request::create('/complains', 'POST', ['action' => 'new']);
        app()->instance('request', $request);

        $response = $controller->post($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(308, $response->getStatusCode());
        $this->assertStringEndsWith('/web/complains/new', $response->getTargetUrl());
    }

    public function test_complains_post_redirects_reply_and_toggle_to_rest_endpoints(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(CompatRedirectController::class);

        foreach (['reply' => 'reply', 'answered' => 'answered', 'unanswered' => 'unanswered'] as $action => $verb) {
            $request = Request::create('/complains', 'POST', ['action' => $action]);
            app()->instance('request', $request);

            $response = $controller->post($request);

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertSame(308, $response->getStatusCode());
            $this->assertStringEndsWith('/web/complains/'.$verb, $response->getTargetUrl());
        }
    }

    private function insertComplain(string $email = 'test@test.com', string $uuid = 'test-uuid-123'): int
    {
        return (int) DB::table('complains')->insertGetId([
            'uuid' => $uuid,
            'email' => $email,
            'body' => 'Test complain body',
            'added' => now()->toDateTimeString(),
            'answered' => 0,
            'ip' => '127.0.0.1',
        ]);
    }

    /**
     * Set up the legacy environment: bind NexusCache to null so that
     * abortResponse() can render without Redis.
     */
    private function setupLegacyEnvironment(): void
    {

        app()->bind(NexusCache::class, fn () => null);

        /** @var ToolRepository&MockInterface $repo */
        $repo = Mockery::mock(ToolRepository::class);
        $repo->shouldReceive('listUserAllPermissions')->andReturn(['staffmem' => true]);
        $repo->shouldReceive('sendMail')->andReturn(null);
        app()->instance(ToolRepository::class, $repo);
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
