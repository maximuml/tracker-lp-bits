<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Contracts\Repositories\ToolRepositoryInterface;
use App\Contracts\Repositories\UserModerationRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\UserClass;
use App\Http\Controllers\SystemBulkController;
use App\Http\Requests\AmountUploadRequest;
use App\Http\Requests\IncrementBulkRequest;
use App\Http\Requests\SendInviteRequest;
use App\Http\Requests\SystemUpdateRequest;
use App\Models\User;
use App\Support\Cache\NexusCache;
use App\Support\CurrentUser;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\MakesCurrentUser;
use Tests\TestCase;

abstract class SystemBulkControllerTestCase extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupLegacyEnvironment();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    protected function setupLegacyEnvironment(): void
    {

        app()->bind(NexusCache::class, fn () => null);

        /** @var ToolRepositoryInterface&MockInterface $repo */
        $repo = Mockery::mock(ToolRepositoryInterface::class);
        $repo->shouldReceive('listUserAllPermissions')->andReturn([]);
        app()->instance(ToolRepositoryInterface::class, $repo);
    }

    protected function jobProp(object $job, string $name): mixed
    {
        return (new \ReflectionProperty($job, $name))->getValue($job);
    }

    protected function loginAsSysop(): User
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::SYSOP->value);

        return $user;
    }

    protected function loginAsStaffLeader(): User
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::STAFFLEADER->value)->create();
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::STAFFLEADER->value);

        return $user;
    }

    /**
     * Enable the invite system and log in as a regular user with invites.
     */
    protected function enableInviteSystem(): User
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'main.invitesystem'],
            ['value' => 'yes', 'autoload' => 1]
        );
        Settings::resetCache();

        /** @var UserModerationRepositoryInterface&MockInterface $moderation */
        $moderation = Mockery::mock(UserModerationRepositoryInterface::class);
        $moderation->shouldReceive('getInviteBtnText')->andReturn('Invite');
        app()->instance(UserModerationRepositoryInterface::class, $moderation);

        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create(['invites' => 5]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::USER->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $post
     * @param  array<string, mixed>  $query
     */
    protected function callTakeAmountUpload(string $method, array $post = [], array $query = []): Response|RedirectResponse
    {
        $controller = app(SystemBulkController::class);
        $request = AmountUploadRequest::create('/web/system/amount-upload', $method, $post + $query);
        app()->instance('request', $request);

        return $controller->amountUpload($request);
    }

    /** @param  array<string, mixed>  $post */
    protected function callTakeIncrementBulk(string $method, array $post = []): Response|RedirectResponse
    {
        $controller = app(SystemBulkController::class);
        $request = IncrementBulkRequest::create('/web/system/increment-bulk', $method, $post);
        app()->instance('request', $request);

        return $controller->incrementBulkSend($request);
    }

    /** @param  array<string, mixed>  $post */
    protected function callTakeupdate(array $post): Response|RedirectResponse
    {
        $controller = app(SystemBulkController::class);
        $request = SystemUpdateRequest::create('/web/system/update', 'POST', $post);
        app()->instance('request', $request);

        return $controller->systemUpdate($request);
    }

    /** @param  array<string, mixed>  $post */
    protected function callTakeinvite(array $post): Response|RedirectResponse
    {
        $controller = app(SystemBulkController::class);
        $request = SendInviteRequest::create('/web/invites/send', 'POST', $post);
        app()->instance('request', $request);

        return $controller->sendInvite($request);
    }

    /**
     * @param  array<string, mixed>|null  $user
     */
    protected function mockCurrentUser(?array $user): void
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

    protected function mockCurrentUserWithDefaults(int $userId, int $class): void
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
