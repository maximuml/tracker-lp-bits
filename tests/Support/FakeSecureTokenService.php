<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\SecureTokenServiceInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class FakeSecureTokenService implements SecureTokenServiceInterface
{
    public function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function digest(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @param  array<string, mixed>  $extraUpdate
     * @return array<string, mixed>|null
     */
    public function consume(string $table, string $token, array $extraUpdate = []): ?array
    {
        $row = $this->validRow($table, $token);
        if ($row === null) {
            return null;
        }

        DB::table($table)->where('id', $row['id'])->whereNull('consumed_at')->update(array_merge([
            'consumed_at' => now()->toDateTimeString(),
        ], $extraUpdate));

        $updated = DB::table($table)->where('id', $row['id'])->first();

        return $updated !== null ? (array) $updated : null;
    }

    public function verify(string $table, string $token): ?array
    {
        return $this->validRow($table, $token);
    }

    /** @param  array<string, mixed>  $extra */
    public function store(string $table, string $token, array $extra = []): int
    {
        return (int) DB::table($table)->insertGetId(array_merge([
            'token_digest' => $this->digest($token),
            'expires_at' => now()->addSeconds(604800)->toDateTimeString(),
            'consumed_at' => null,
            'revoked' => 0,
            'created_at' => now()->toDateTimeString(),
        ], $extra));
    }

    public function emailChangeDigest(string $token, string $email): string
    {
        return hash('sha256', $token."\x00".$email);
    }

    public function verifyEmailChangeToken(string $storedSecret, string $email, string $token): bool
    {
        return strlen($token) === 64 && $storedSecret !== '' && hash_equals($storedSecret, $this->emailChangeDigest($token, $email));
    }

    public function revokeUnconsumed(string $table, int $userId): void
    {
        DB::table($table)->where('user_id', $userId)->whereNull('consumed_at')->update(['revoked' => 1]);
    }

    /** @return array<string, mixed>|null */
    private function validRow(string $table, string $token): ?array
    {
        $row = DB::table($table)->where('token_digest', $this->digest($token))->first();
        if ($row === null || $row->consumed_at !== null || (int) $row->revoked === 1) {
            return null;
        }
        if ($row->expires_at !== null && now()->gt(Carbon::parse($row->expires_at))) {
            return null;
        }

        return (array) $row;
    }
}
