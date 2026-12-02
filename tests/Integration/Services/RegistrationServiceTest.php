<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\SecureTokenServiceInterface;
use App\Enums\UserClass as UserClassEnum;
use App\Enums\UserStatus;
use App\Exceptions\AuthenticationException;
use App\Services\EmailConfirmation;
use App\Services\RegistrationService;
use App\Services\WebAuthService;
use App\Support\Config\SiteConfig;
use App\Support\State\SettingsState;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Attributes\TestCategory;
use Tests\Support\FakeSecureTokenService;
use Tests\TestCase;

/**
 * Unit tests for RegistrationService.
 *
 * Covers assertCanRegister (IP ban, registration toggles, max users,
 * max accounts per IP) and confirm (account confirmation flow).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class RegistrationServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('users')->delete();
        DB::table('loginattempts')->delete();
        DB::table('email_confirmation_tokens')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        // Reset Settings static cache so SiteConfig reads fresh DB values
        $this->app->instance(SecureTokenServiceInterface::class, new FakeSecureTokenService);
        $this->resetSettingsCache();
    }

    private function resetSettingsCache(): void
    {
        SettingsState::instance()->settings = null;
        SettingsState::instance()->fromDb = null;
    }

    private function service(): RegistrationService
    {
        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $this->app->instance(WebAuthService::class, $authService);

        return app(RegistrationService::class);
    }

    private function serviceWithAuth(WebAuthService $authService): RegistrationService
    {
        $this->app->instance(WebAuthService::class, $authService);

        return app(RegistrationService::class);
    }

    /** @return array<string, string> */
    private function emptyLang(): array
    {
        return [];
    }

    /** @param  array<string, mixed>  $overrides */
    private function insertUser(array $overrides = []): int
    {
        $defaults = [
            'username' => 'testuser',
            'email' => 'test@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => 'passkey',
            'class' => UserClassEnum::USER->value,
            'added' => now()->toDateTimeString(),
            'last_access' => now()->toDateTimeString(),
            'status' => 1,
            'enabled' => 1,
        ];

        return DB::table('users')->insertGetId(array_merge($defaults, $overrides));
    }

    // --- assertCanRegister ---

    public function test_assert_can_register_rethrows_banned_ip(): void
    {
        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService
            ->shouldReceive('assertNotBanned')
            ->with('1.2.3.4')
            ->once()
            ->andThrow(new AuthenticationException('banned'));

        $this->expectException(AuthenticationException::class);

        $this->serviceWithAuth($authService)
            ->assertCanRegister('normal', '1.2.3.4', $this->emptyLang(), $this->emptyLang());
    }

    public function test_assert_can_register_passes_for_normal_when_registration_open(): void
    {
        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService
            ->shouldReceive('assertNotBanned')
            ->with('10.0.0.1')
            ->once();

        $this->serviceWithAuth($authService)
            ->assertCanRegister('normal', '10.0.0.1', $this->emptyLang(), $this->emptyLang());
        $this->expectNotToPerformAssertions();
    }

    public function test_assert_can_register_passes_for_invite_when_invite_system_enabled(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'main.invitesystem'],
            ['value' => 'yes'],
        );
        $this->resetSettingsCache();

        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService
            ->shouldReceive('assertNotBanned')
            ->with('10.0.0.2')
            ->once();

        $this->serviceWithAuth($authService)
            ->assertCanRegister('invite', '10.0.0.2', $this->emptyLang(), $this->emptyLang());
        $this->expectNotToPerformAssertions();
    }

    public function test_assert_can_register_rejects_when_max_users_reached(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'main.maxusers'],
            ['value' => '1'],
        );
        $this->resetSettingsCache();

        $this->insertUser(['username' => 'existinguser', 'email' => 'existing@test.com']);

        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService
            ->shouldReceive('assertNotBanned')
            ->with('10.0.0.3')
            ->once();

        $this->expectException(AuthenticationException::class);

        $this->serviceWithAuth($authService)
            ->assertCanRegister('normal', '10.0.0.3', $this->emptyLang(), $this->emptyLang());
    }

    public function test_assert_can_register_rejects_when_max_ip_accounts_exceeded(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'security.maxip'],
            ['value' => '1'],
        );
        $this->resetSettingsCache();

        $this->insertUser(['username' => 'user0', 'email' => 'user0@test.com', 'ip' => '10.0.0.99']);
        $this->insertUser(['username' => 'user1', 'email' => 'user1@test.com', 'ip' => '10.0.0.99']);

        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService
            ->shouldReceive('assertNotBanned')
            ->with('10.0.0.99')
            ->once();

        try {
            $this->serviceWithAuth($authService)
                ->assertCanRegister('normal', '10.0.0.99', $this->emptyLang(), $this->emptyLang());
            $this->fail('Expected AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertSame(
                (string) (__('functions.std_the_ip'))
                .htmlspecialchars('10.0.0.99')
                .(string) (__('functions.std_used_many_times'))
                .htmlspecialchars((string) SiteConfig::current()->basic->siteName())
                .'.',
                $e->getMessage(),
            );
        }
    }

    public function test_assert_can_register_rejects_at_exact_max_ip_boundary(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'security.maxip'],
            ['value' => '2'],
        );
        $this->resetSettingsCache();

        $this->insertUser(['username' => 'boundary1', 'email' => 'boundary1@test.com', 'ip' => '10.0.0.98']);
        $this->insertUser(['username' => 'boundary2', 'email' => 'boundary2@test.com', 'ip' => '10.0.0.98']);

        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService
            ->shouldReceive('assertNotBanned')
            ->with('10.0.0.98')
            ->once();

        $this->expectException(AuthenticationException::class);

        $this->serviceWithAuth($authService)
            ->assertCanRegister('normal', '10.0.0.98', $this->emptyLang(), $this->emptyLang());
    }

    public function test_assert_can_register_allows_one_below_max_ip_boundary(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'security.maxip'],
            ['value' => '2'],
        );
        $this->resetSettingsCache();

        $this->insertUser(['username' => 'belowboundary', 'email' => 'belowboundary@test.com', 'ip' => '10.0.0.97']);

        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService
            ->shouldReceive('assertNotBanned')
            ->with('10.0.0.97')
            ->once();

        $this->serviceWithAuth($authService)
            ->assertCanRegister('normal', '10.0.0.97', $this->emptyLang(), $this->emptyLang());
        $this->expectNotToPerformAssertions();
    }

    public function test_email_confirmation_verify_captcha_stays_public(): void
    {
        $this->assertTrue(
            (new \ReflectionMethod(EmailConfirmation::class, 'verifyCaptcha'))->isPublic(),
        );
    }

    // --- confirm ---

    public function test_confirm_throws_404_for_nonexistent_user(): void
    {
        $this->expectException(HttpException::class);

        $this->service()->confirm(999999, 'wrongtoken', '1.2.3.4');
    }

    public function test_confirm_returns_user_if_already_confirmed(): void
    {
        $secret = 'testsecret123';
        $id = $this->insertUser([
            'username' => 'confirmeduser',
            'email' => 'confirmed@test.com',
            'secret' => $secret,
            'passkey' => 'passkey123',
            'status' => 1,
            'editsecret' => '',
        ]);

        $user = $this->service()->confirm($id, 'wrongtoken', '1.2.3.4');

        $this->assertSame(UserStatus::CONFIRMED, $user->status);
    }

    public function test_confirm_throws_404_for_pending_user_with_wrong_token(): void
    {
        $id = $this->insertUser([
            'username' => 'pendinguser',
            'email' => 'pending@test.com',
            'secret' => 'testsecret456',
            'passkey' => 'passkey456',
            'status' => 0,
            'editsecret' => 'testsecret456',
        ]);

        $this->expectException(HttpException::class);

        $this->service()->confirm($id, 'wrongtoken', '1.2.3.4');
    }

    public function test_confirm_confirms_pending_user_with_correct_token(): void
    {
        $id = $this->insertUser([
            'username' => 'pendinguser2',
            'email' => 'pending2@test.com',
            'secret' => 'testsecret789',
            'passkey' => 'passkey789',
            'status' => 0,
            'editsecret' => 'testsecret789',
        ]);

        // W1-05: Generate a real secure token for this user
        $tokenService = app(SecureTokenServiceInterface::class);
        $token = $tokenService->generate();
        $tokenService->store('email_confirmation_tokens', $token, [
            'user_id' => $id,
            'ip' => '1.2.3.4',
        ]);

        $user = $this->service()->confirm($id, $token, '1.2.3.4');

        $this->assertSame(UserStatus::CONFIRMED, $user->status);
        $this->assertSame('', $user->editsecret);
    }

    public function test_confirm_throws_404_for_token_with_wrong_user_id(): void
    {
        $id1 = $this->insertUser([
            'username' => 'pendinguser3',
            'email' => 'pending3@test.com',
            'status' => 0,
            'editsecret' => 'secret3',
        ]);
        $id2 = $this->insertUser([
            'username' => 'pendinguser4',
            'email' => 'pending4@test.com',
            'status' => 0,
            'editsecret' => 'secret4',
        ]);

        // Generate token for id1 but try to confirm id2
        $tokenService = app(SecureTokenServiceInterface::class);
        $token = $tokenService->generate();
        $tokenService->store('email_confirmation_tokens', $token, [
            'user_id' => $id1,
            'ip' => '1.2.3.4',
        ]);

        $this->expectException(HttpException::class);

        $this->service()->confirm($id2, $token, '1.2.3.4');
    }

    // --- resendConfirmation ---

    public function test_resend_confirmation_throws_when_admin_verification_required(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'main.verification'],
            ['value' => 'admin'],
        );
        $this->resetSettingsCache();

        $this->expectException(AuthenticationException::class);

        $this->service()->resendConfirmation(
            ['email' => 'test@test.com'],
            '1.2.3.4',
            'en',
            $this->emptyLang(),
            $this->emptyLang(),
        );
    }

    public function test_resend_confirmation_throws_on_blank_fields(): void
    {
        $this->setEmailVerification();
        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService->shouldReceive('assertNotBanned')->with('1.2.3.4')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturn(false);

        $this->expectException(AuthenticationException::class);

        $this->serviceWithAuth($authService)->resendConfirmation(
            ['email' => ''],
            '1.2.3.4',
            'en',
            $this->emptyLang(),
            $this->emptyLang(),
        );
    }

    public function test_resend_confirmation_throws_on_invalid_email(): void
    {
        $this->setEmailVerification();
        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService->shouldReceive('assertNotBanned')->with('1.2.3.4')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturn(false);
        $authService->shouldReceive('recordFailedAttempt')->with('1.2.3.4')->once();

        $this->expectException(AuthenticationException::class);

        $this->serviceWithAuth($authService)->resendConfirmation(
            ['email' => 'not-an-email'],
            '1.2.3.4',
            'en',
            $this->emptyLang(),
            $this->emptyLang(),
        );
    }

    public function test_resend_confirmation_throws_when_email_not_found(): void
    {
        $this->setEmailVerification();
        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService->shouldReceive('assertNotBanned')->with('1.2.3.4')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturn(false);
        $authService->shouldReceive('recordFailedAttempt')->with('1.2.3.4')->once();

        $this->expectException(AuthenticationException::class);

        $this->serviceWithAuth($authService)->resendConfirmation(
            ['email' => 'nonexistent@test.com'],
            '1.2.3.4',
            'en',
            $this->emptyLang(),
            $this->emptyLang(),
        );
    }

    public function test_resend_confirmation_throws_when_user_already_confirmed(): void
    {
        $this->setEmailVerification();
        $this->insertUser([
            'username' => 'confirmeduser2',
            'email' => 'already@confirmed.com',
        ]);

        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService->shouldReceive('assertNotBanned')->with('1.2.3.4')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturn(false);
        $authService->shouldReceive('recordFailedAttempt')->with('1.2.3.4')->once();

        $this->expectException(AuthenticationException::class);

        $this->serviceWithAuth($authService)->resendConfirmation(
            ['email' => 'already@confirmed.com'],
            '1.2.3.4',
            'en',
            $this->emptyLang(),
            $this->emptyLang(),
        );
    }

    /**
     * Regression: a guest resend request must not overwrite the pending
     * user's credentials — otherwise anyone who knows a pending email
     * could take over the account once the victim clicks the mailed
     * confirmation link.
     */
    public function test_resend_confirmation_preserves_user_credentials(): void
    {
        $this->setEmailVerification();
        $id = $this->insertUser([
            'username' => 'pendinguser',
            'email' => 'pending@test.com',
            'status' => UserStatus::PENDING->value,
            'passhash' => 'original_hash',
            'secret' => 'original_secret',
            'editsecret' => 'original_editsecret',
            'auth_version' => 3,
        ]);

        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $authService->shouldReceive('assertNotBanned')->with('1.2.3.4')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturn(false);

        $redirect = $this->serviceWithAuth($authService)->resendConfirmation(
            ['email' => 'pending@test.com', 'wantpassword' => 'attacker_pass', 'passagain' => 'attacker_pass'],
            '1.2.3.4',
            'en',
            $this->emptyLang(),
            $this->emptyLang(),
        );

        $this->assertStringStartsWith('/web/ok', $redirect);

        $row = (array) DB::table('users')->where('id', $id)->first();
        $this->assertSame('original_hash', $row['passhash']);
        $this->assertSame('original_secret', $row['secret']);
        $this->assertSame('original_editsecret', $row['editsecret']);
        $this->assertSame(3, (int) $row['auth_version']);

        // A fresh confirmation token is still issued for the pending user.
        $this->assertSame(1, DB::table('email_confirmation_tokens')->where('user_id', $id)->count());
    }

    private function setEmailVerification(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'main.verification'],
            ['value' => 'email'],
        );
        $this->resetSettingsCache();
    }
}
