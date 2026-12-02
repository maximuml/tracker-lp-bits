<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\SecureTokenServiceInterface;
use App\Enums\UserClass as UserClassEnum;
use App\Enums\UserStatus;
use App\Services\EmailConfirmation;
use App\Services\WebAuthService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\FakeSecureTokenService;
use Tests\TestCase;

abstract class EmailConfirmationTestCase extends TestCase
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

        $this->app->instance(SecureTokenServiceInterface::class, new FakeSecureTokenService);
        $this->resetSettingsCache();
    }

    protected function resetSettingsCache(): void
    {
        Settings::resetCache();
    }

    protected function enableEmailVerification(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'main.verification'],
            ['value' => 'email'],
        );
        $this->resetSettingsCache();
    }

    /** @param  array<string, mixed>  $overrides */
    protected function insertUser(array $overrides = []): int
    {
        $defaults = [
            'username' => 'confirmuser',
            'email' => 'confirm@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => 'passkey',
            'class' => UserClassEnum::USER->value,
            'added' => now()->toDateTimeString(),
            'last_access' => now()->toDateTimeString(),
            'status' => UserStatus::PENDING->value,
            'enabled' => 1,
        ];

        return DB::table('users')->insertGetId(array_merge($defaults, $overrides));
    }

    /** @return array{0: EmailConfirmation, 1: WebAuthService&Mockery\MockInterface} */
    protected function serviceWithMockedAuth(): array
    {
        /** @var WebAuthService&Mockery\MockInterface $authService */
        $authService = Mockery::mock(WebAuthService::class);
        $this->app->instance(WebAuthService::class, $authService);

        return [app(EmailConfirmation::class), $authService];
    }
}
