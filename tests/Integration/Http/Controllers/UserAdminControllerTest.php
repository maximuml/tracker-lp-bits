<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\DTOs\Auth\ActorContext;
use App\Enums\UserClass;
use App\Http\Controllers\UserAdminController;
use App\Http\Requests\AddUserRequest;
use App\Http\Requests\ResetUserRequest;
use App\Models\User;
use App\Support\Cache\NexusCache;
use App\Support\CurrentUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\TestCase;

/**
 * Contract tests for POST /web/admin/users/reset — staff password resets.
 * Zero coverage before: a flipped class-hierarchy comparison lets an admin
 * reset a HIGHER-class account's password (privilege escalation), and a
 * flipped match check accepts typoed passwords.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class UserAdminControllerTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        app()->bind(NexusCache::class, fn () => null);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** @param array<string, mixed> $post */
    private function makeRequest(array $post): ResetUserRequest
    {
        $request = ResetUserRequest::create('/web/admin/users/reset', 'POST', $post);
        app()->instance('request', $request);

        return $request;
    }

    private function actAsClass(int $class): User
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => $class]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, $class);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payloadFor(string $username, array $overrides = []): array
    {
        return array_merge([
            'username' => $username,
            'newpassword' => 'newpass123',
            'newpasswordagain' => 'newpass123',
        ], $overrides);
    }

    public function test_reset_denies_non_admin(): void
    {
        $this->actAsClass(UserClass::USER->value);
        /** @var User $target */
        $target = User::factory()->create(['class' => UserClass::USER->value]);
        $oldHash = (string) $target->passhash;

        $controller = app(UserAdminController::class);
        $response = $controller->resetSubmit($this->makeRequest($this->payloadFor((string) $target->username)));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($oldHash, (string) $fresh->passhash);
    }

    public function test_reset_admin_can_reset_lower_class_user(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        /** @var User $target */
        $target = User::factory()->create(['class' => UserClass::USER->value]);
        $oldHash = (string) $target->passhash;
        $oldVersion = (int) $target->auth_version;

        $controller = app(UserAdminController::class);
        $controller->resetSubmit($this->makeRequest($this->payloadFor((string) $target->username)));

        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertNotSame($oldHash, (string) $fresh->passhash);
        $this->assertSame($oldVersion + 1, (int) $fresh->auth_version);
    }

    public function test_reset_admin_cannot_reset_higher_class(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        /** @var User $target */
        $target = User::factory()->create(['class' => UserClass::SYSOP->value]);
        $oldHash = (string) $target->passhash;

        $controller = app(UserAdminController::class);
        $response = $controller->resetSubmit($this->makeRequest($this->payloadFor((string) $target->username)));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('enough permission', (string) $response->getContent());
        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($oldHash, (string) $fresh->passhash);
    }

    public function test_reset_admin_cannot_reset_equal_class(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        /** @var User $target */
        $target = User::factory()->create(['class' => UserClass::ADMINISTRATOR->value]);
        $oldHash = (string) $target->passhash;

        $controller = app(UserAdminController::class);
        $response = $controller->resetSubmit($this->makeRequest($this->payloadFor((string) $target->username)));

        $this->assertInstanceOf(Response::class, $response);
        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($oldHash, (string) $fresh->passhash);
    }

    public function test_reset_rejects_password_mismatch(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        /** @var User $target */
        $target = User::factory()->create(['class' => UserClass::USER->value]);
        $oldHash = (string) $target->passhash;

        $controller = app(UserAdminController::class);
        $response = $controller->resetSubmit($this->makeRequest($this->payloadFor((string) $target->username, ['newpasswordagain' => 'different123'])));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('The passwords', (string) $response->getContent());
        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($oldHash, (string) $fresh->passhash);
    }

    public function test_reset_rejects_short_password(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        /** @var User $target */
        $target = User::factory()->create(['class' => UserClass::USER->value]);
        $oldHash = (string) $target->passhash;

        $controller = app(UserAdminController::class);
        $response = $controller->resetSubmit($this->makeRequest($this->payloadFor((string) $target->username, ['newpassword' => '12345', 'newpasswordagain' => '12345'])));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('too short', (string) $response->getContent());
        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($oldHash, (string) $fresh->passhash);
    }

    public function test_reset_rejects_blank_fields(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        /** @var User $target */
        $target = User::factory()->create(['class' => UserClass::USER->value]);
        $oldHash = (string) $target->passhash;

        $controller = app(UserAdminController::class);
        $response = $controller->resetSubmit($this->makeRequest($this->payloadFor((string) $target->username, ['newpassword' => ''])));

        $this->assertInstanceOf(Response::class, $response);
        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($oldHash, (string) $fresh->passhash);
    }

    public function test_reset_rejects_unknown_username(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);

        $controller = app(UserAdminController::class);
        $response = $controller->resetSubmit($this->makeRequest($this->payloadFor('no-such-user-xyz')));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('that username', (string) $response->getContent());
    }

    /** @param array<string, mixed>|null $user */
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

    public function test_adduser_denies_non_admin_and_creates_nothing(): void
    {
        $this->actAsClass(UserClass::USER->value);
        $before = User::query()->count();

        $controller = app(UserAdminController::class);
        $response = $controller->adduserSubmit($this->makeAddUserRequest([
            'username' => 'brandnewuser',
            'email' => 'brandnew@example.com',
            'password' => 'password123',
            'password2' => 'password123',
        ]));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('denied', (string) $response->getContent());
        $this->assertSame($before, User::query()->count());
    }

    public function test_adduser_admin_creates_user_with_hashed_password(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);

        $controller = app(UserAdminController::class);
        $controller->adduserSubmit($this->makeAddUserRequest([
            'username' => 'brandnewuser',
            'email' => 'brandnew@example.com',
            'password' => 'password123',
            'password2' => 'password123',
        ]));

        $created = User::query()->where('username', 'brandnewuser')->first();
        $this->assertNotNull($created);
        $this->assertSame('brandnew@example.com', (string) $created->email);
        $this->assertNotSame('password123', (string) $created->passhash);
        $this->assertTrue(password_verify('password123', (string) $created->passhash) || str_starts_with((string) $created->passhash, '$argon2'));
    }

    public function test_adduser_rejects_duplicate_email(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        /** @var User $existing */
        $existing = User::factory()->create(['email' => 'taken@example.com']);
        $before = User::query()->count();

        $controller = app(UserAdminController::class);
        $response = $controller->adduserSubmit($this->makeAddUserRequest([
            'username' => 'someothername',
            'email' => 'taken@example.com',
            'password' => 'password123',
            'password2' => 'password123',
        ]));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame($before, User::query()->count());
    }

    public function test_adduser_rejects_password_mismatch(): void
    {
        $this->actAsClass(UserClass::ADMINISTRATOR->value);
        $before = User::query()->count();

        $controller = app(UserAdminController::class);
        $controller->adduserSubmit($this->makeAddUserRequest([
            'username' => 'mismatchuser',
            'email' => 'mismatch@example.com',
            'password' => 'password123',
            'password2' => 'different123',
        ]));

        $this->assertSame($before, User::query()->count());
    }

    /** @param array<string, mixed> $post */
    private function makeAddUserRequest(array $post): AddUserRequest
    {
        $request = AddUserRequest::create('/web/admin/users/add', 'POST', $post);
        app()->instance('request', $request);

        return $request;
    }
}
