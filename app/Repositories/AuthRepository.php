<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\AuthRepositoryInterface;
use App\Enums\LoginAttemptType;
use App\Enums\UserStatus;
use App\Models\LoginAttempt;
use App\Models\RegImage;
use App\Models\User;
use App\Support\UserPartitionSync;
use Illuminate\Support\Facades\DB;

class AuthRepository extends BaseRepository implements AuthRepositoryInterface
{
    public function getLoginAttemptsSum(string $ip): int
    {
        return (int) DB::table('loginattempts')->where('ip', $ip)->sum('attempts');
    }

    public function banLoginAttempts(string $ip): void
    {
        DB::table('loginattempts')->where('ip', $ip)->update(['banned' => true]);
    }

    public function recordFailedLogin(string $ip, bool $recover): void
    {
        $count = (int) DB::table('loginattempts')->where('ip', $ip)->count();

        if ($count === 0) {
            DB::table('loginattempts')->insert([
                'ip' => $ip,
                'added' => date('Y-m-d H:i:s'),
                'attempts' => 1,
            ]);
        } else {
            DB::table('loginattempts')
                ->where('ip', $ip)
                ->increment('attempts');
        }

        if ($recover) {
            DB::table('loginattempts')->where('ip', $ip)->update(['type' => LoginAttemptType::RECOVER->value]);
        }
    }

    public function updateUserLang(int $userId, int $langId): void
    {
        DB::table('users')->where('id', $userId)->update(['lang' => $langId]);
        UserPartitionSync::sync($userId, ['lang' => $langId]);
    }

    public function countUsers(): int
    {
        return (int) DB::table('users')->count();
    }

    public function countUsersByIp(string $ip): int
    {
        return (int) DB::table('users')->where('ip', $ip)->count();
    }

    public function getUserIdByUsername(string $username): ?int
    {
        $id = DB::table('users')
            ->whereRaw('LOWER(username) = LOWER(?)', [$username])
            ->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    public function isIpBanned(int $nip): bool
    {
        return DB::table('bans')
            ->where('first', '<=', $nip)
            ->where('last', '>=', $nip)
            ->exists();
    }

    public function updateUserPasskey(int $userId, string $passkey): void
    {
        DB::table('users')->where('id', $userId)->update(['passkey' => $passkey]);
    }

    /**
     * @param  array<string, mixed>  $update
     */
    public function updateLogin(int $userId, array $update): void
    {
        User::query()->where('id', $userId)->update($update);
    }

    public function getAuthVersion(int $userId): ?int
    {
        $version = User::query()->where('id', $userId)->value('auth_version');

        return is_numeric($version) ? (int) $version : null;
    }

    public function getPasskeyByUserId(int $userId): ?string
    {
        $user = User::query()->where('id', $userId)->first(['id', 'passkey']);

        return $user?->passkey;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUserArrayForCookie(int $userId, bool $shouldIgnoreEnabled): ?array
    {
        $query = DB::table('users')
            ->where('id', $userId)
            ->where('status', UserStatus::CONFIRMED->value);
        if (! $shouldIgnoreEnabled) {
            $query->where('enabled', true);
        }
        $result = $query->first();

        /** @var array<string, mixed>|null */
        return $result ? array_merge((array) $result, array_values((array) $result)) : null;
    }

    public function findUserModelForCookie(int $userId, bool $shouldIgnoreEnabled): ?User
    {
        $row = User::query()->find($userId);
        if (! $row) {
            return null;
        }
        $checkFields = ['status'];
        if (! $shouldIgnoreEnabled) {
            $checkFields[] = 'enabled';
        }
        $row->checkIsNormal($checkFields);

        return $row;
    }

    public function deleteStaleLoginAttempts(string $before): int
    {
        $deleted = LoginAttempt::query()
            ->where('banned', false)
            ->where('added', '<', $before)
            ->delete();

        return is_int($deleted) ? $deleted : 0;
    }

    public function deleteRegImages(): int
    {
        $deleted = RegImage::query()->delete();

        return is_int($deleted) ? $deleted : 0;
    }
}
