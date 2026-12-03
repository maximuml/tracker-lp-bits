<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Services\SecureTokenService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * DB-backed tests for the consume()/verify() state machine of bearer
 * tokens: consumed, revoked and expired rows must all be rejected, and
 * a successful consume must atomically mark the row. The unit-level
 * digest tests do not touch these paths — mutation coverage showed the
 * revoked-check mutants escaping entirely.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class SecureTokenConsumeTest extends TestCase
{
    use DatabaseTransactions;

    private const TABLE = 'password_recovery_tokens';

    private SecureTokenService $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokens = app(SecureTokenService::class);
    }

    /** @param array<string, mixed> $overrides */
    private function storeToken(string $plaintext, array $overrides = []): int
    {
        $id = $this->tokens->store(self::TABLE, $plaintext, array_merge(['user_id' => 1], $overrides));
        if ($overrides !== []) {
            DB::table(self::TABLE)->where('id', $id)->update($overrides);
        }

        return $id;
    }

    public function test_consume_valid_token_marks_row_consumed(): void
    {
        $plaintext = bin2hex(random_bytes(32));
        $this->storeToken($plaintext);

        $row = $this->tokens->consume(self::TABLE, $plaintext);

        $this->assertNotNull($row);
        $this->assertNotNull($row['consumed_at'] ?? null);
    }

    public function test_consume_revoked_token_returns_null(): void
    {
        $plaintext = bin2hex(random_bytes(32));
        $this->storeToken($plaintext, ['revoked' => 1]);

        $this->assertNull($this->tokens->consume(self::TABLE, $plaintext));
        // …and the row must NOT be marked consumed either.
        $this->assertNull(DB::table(self::TABLE)->where('token_digest', $this->tokens->digest($plaintext))->value('consumed_at'));
    }

    public function test_verify_revoked_token_returns_null(): void
    {
        $plaintext = bin2hex(random_bytes(32));
        $this->storeToken($plaintext, ['revoked' => 1]);

        $this->assertNull($this->tokens->verify(self::TABLE, $plaintext));
    }

    public function test_consume_already_consumed_token_returns_null(): void
    {
        $plaintext = bin2hex(random_bytes(32));
        $this->storeToken($plaintext);

        $this->assertNotNull($this->tokens->consume(self::TABLE, $plaintext));
        $this->assertNull($this->tokens->consume(self::TABLE, $plaintext));
    }

    public function test_consume_expired_token_returns_null(): void
    {
        $plaintext = bin2hex(random_bytes(32));
        $this->storeToken($plaintext, ['expires_at' => now()->subHour()->toDateTimeString()]);

        $this->assertNull($this->tokens->consume(self::TABLE, $plaintext));
    }

    public function test_verify_valid_token_returns_row_without_consuming(): void
    {
        $plaintext = bin2hex(random_bytes(32));
        $this->storeToken($plaintext);

        $row = $this->tokens->verify(self::TABLE, $plaintext);

        $this->assertNotNull($row);
        $this->assertNull(DB::table(self::TABLE)->where('token_digest', $this->tokens->digest($plaintext))->value('consumed_at'));
    }

    public function test_verify_expired_token_returns_null(): void
    {
        $plaintext = bin2hex(random_bytes(32));
        $this->storeToken($plaintext, ['expires_at' => now()->subHour()->toDateTimeString()]);

        $this->assertNull($this->tokens->verify(self::TABLE, $plaintext));
    }

    public function test_consume_unknown_token_returns_null(): void
    {
        $this->assertNull($this->tokens->consume(self::TABLE, bin2hex(random_bytes(32))));
    }

    public function test_email_change_digest_exact_construction(): void
    {
        // Pins the exact digest construction: token, NUL separator, email —
        // in that order. Dropping or reordering any operand must change
        // the output (cross-construction collision resistance).
        $token = str_repeat('ab', 32);
        $email = 'user@example.com';

        $this->assertSame(
            hash('sha256', $token."\x00".$email),
            $this->tokens->emailChangeDigest($token, $email),
        );
        $this->assertNotSame(
            hash('sha256', $token.$email),
            $this->tokens->emailChangeDigest($token, $email),
        );
        $this->assertNotSame(
            hash('sha256', $email."\x00".$token),
            $this->tokens->emailChangeDigest($token, $email),
        );
    }
}
