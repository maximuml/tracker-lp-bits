<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Enums\UserStatus;
use App\Exceptions\AuthenticationException;
use App\Models\User;
use App\Services\WebAuthService;
use App\Support\PasswordHasher;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Regression: account status (pending/disabled) and the TOTP check ran
 * before password verification, so each distinct error message was an
 * oracle — an unauthenticated caller could enumerate account status and
 * probe 2FA codes without knowing the password. The password must be
 * verified first; status/2FA details only after.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class WebAuthServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection()->flushdb();
        DB::table('settings')->updateOrInsert(
            ['name' => 'security.iv'],
            ['value' => 'no'],
        );
        Settings::resetCache();
    }

    private function authenticate(string $username, string $password, string $twoStepCode = ''): string
    {
        try {
            app(WebAuthService::class)->authenticate(
                ['username' => $username, 'password' => $password, 'two_step_code' => $twoStepCode],
                '203.0.113.10',
            );
        } catch (AuthenticationException $e) {
            return $e->getMessage();
        }

        return 'ok';
    }

    public function test_md5_hash_with_auth_key_is_not_accepted(): void
    {
        $password = 'legacy-password';
        $secret = 'legacy-secret';
        $user = User::factory()->create([
            'secret' => $secret,
            'passhash' => md5($secret.$password.$secret),
            'passhash_algo' => PasswordHasher::ALGO_MD5,
            'auth_key' => 'non-empty-auth-key',
        ]);

        $this->assertFalse(app(WebAuthService::class)->validatePassword($user, $password));
    }

    public function test_md5_hash_without_auth_key_is_accepted_and_upgraded(): void
    {
        $password = 'legacy-password';
        $secret = 'legacy-secret';
        $user = User::factory()->create([
            'secret' => $secret,
            'passhash' => md5($secret.$password.$secret),
            'passhash_algo' => PasswordHasher::ALGO_MD5,
            'auth_key' => '',
        ]);

        $this->assertTrue(app(WebAuthService::class)->validatePassword($user, $password));
        $user->refresh();
        $this->assertSame(PasswordHasher::ALGO_ARGON2ID, $user->passhash_algo);
        $this->assertTrue(password_verify($password, (string) $user->passhash));
    }

    public function test_pending_user_with_wrong_password_gets_generic_error(): void
    {
        $user = User::factory()->create(['status' => UserStatus::PENDING->value]);

        $this->assertSame(
            'Username or password invalid.',
            $this->authenticate($user->username, 'wrongpassword'),
        );
    }

    public function test_two_step_user_with_wrong_password_gets_generic_error(): void
    {
        $user = User::factory()->create(['two_step_secret' => 'JBSWY3DPEHPK3PXP']);

        $this->assertSame(
            'Username or password invalid.',
            $this->authenticate($user->username, 'wrongpassword'),
        );
    }

    public function test_pending_user_with_correct_password_gets_unconfirmed(): void
    {
        $user = User::factory()->create(['status' => UserStatus::PENDING->value]);

        $this->assertSame(
            'Account unconfirmed.',
            $this->authenticate($user->username, '123456'),
        );
    }

    public function test_two_step_user_with_correct_password_gets_code_prompt(): void
    {
        $user = User::factory()->create(['two_step_secret' => 'JBSWY3DPEHPK3PXP']);

        $this->assertSame(
            'Require two-step code.',
            $this->authenticate($user->username, '123456'),
        );
    }

    public function test_disabled_user_without_ban_log_gets_plain_disabled_error(): void
    {
        $user = User::factory()->disabled()->create();

        $this->assertSame(
            'Account disabled.',
            $this->authenticate($user->username, '123456'),
        );
    }

    public function test_disabled_user_with_ban_log_gets_reason_in_error(): void
    {
        $user = User::factory()->disabled()->create();
        DB::table('user_ban_logs')->insert([
            'uid' => $user->id,
            'username' => $user->username,
            'operator' => 1,
            'reason' => 'Cheating on ratio',
        ]);

        $this->assertSame(
            'Account disabled. Reason: Cheating on ratio',
            $this->authenticate($user->username, '123456'),
        );
    }

    public function test_disabled_user_with_wrong_password_gets_generic_error_without_reason(): void
    {
        $user = User::factory()->disabled()->create();
        DB::table('user_ban_logs')->insert([
            'uid' => $user->id,
            'username' => $user->username,
            'operator' => 1,
            'reason' => 'Cheating on ratio',
        ]);

        $this->assertSame(
            'Username or password invalid.',
            $this->authenticate($user->username, 'wrongpassword'),
        );
    }
}
