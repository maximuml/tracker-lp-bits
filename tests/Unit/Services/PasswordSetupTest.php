<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\AuthenticationException;
use App\Services\PasswordSetup;
use App\Support\Security\PasskeyGenerator;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * PasswordSetup enforces the registration password policy — its length
 * constants are the single source also rendered into the client-side
 * check's data attributes (UX-audit-3 №15).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class PasswordSetupTest extends TestCase
{
    private function service(): PasswordSetup
    {
        return new PasswordSetup(new PasskeyGenerator);
    }

    public function test_threshold_constants_match_legacy_policy(): void
    {
        $this->assertSame(6, PasswordSetup::MIN_PASSWORD_LENGTH);
        $this->assertSame(40, PasswordSetup::MAX_PASSWORD_LENGTH);
    }

    public function test_validate_accepts_boundary_lengths(): void
    {
        $this->service()->validate(str_repeat('a', PasswordSetup::MIN_PASSWORD_LENGTH), str_repeat('a', PasswordSetup::MIN_PASSWORD_LENGTH), 'user', 'signup');
        $this->service()->validate(str_repeat('a', PasswordSetup::MAX_PASSWORD_LENGTH), str_repeat('a', PasswordSetup::MAX_PASSWORD_LENGTH), 'user', 'signup');
        $this->addToAssertionCount(2);
    }

    public function test_validate_rejects_mismatch(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->service()->validate('abcdef', 'abcdefg', 'user', 'signup');
    }

    public function test_validate_rejects_too_short(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->service()->validate(str_repeat('a', PasswordSetup::MIN_PASSWORD_LENGTH - 1), str_repeat('a', PasswordSetup::MIN_PASSWORD_LENGTH - 1), 'user', 'signup');
    }

    public function test_validate_rejects_too_long(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->service()->validate(str_repeat('a', PasswordSetup::MAX_PASSWORD_LENGTH + 1), str_repeat('a', PasswordSetup::MAX_PASSWORD_LENGTH + 1), 'user', 'signup');
    }

    public function test_validate_rejects_password_equal_username(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->service()->validate('username', 'username', 'username', 'signup');
    }

    public function test_for_new_user_returns_hash_shape_with_passkey(): void
    {
        $result = $this->service()->forNewUser('secret-password');

        $this->assertArrayHasKey('passhash', $result);
        $this->assertArrayHasKey('passhash_algo', $result);
        $this->assertArrayHasKey('secret', $result);
        $this->assertArrayHasKey('passkey', $result);
        $this->assertTrue(password_verify('secret-password', $result['passhash']));
        $this->assertSame(32, strlen($result['passkey']));
    }
}
