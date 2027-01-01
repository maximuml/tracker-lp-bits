<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Cache;
use App\Support\UserPartitionSync;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Misc users-table access that does not belong to a dedicated domain
 * repository: login/recovery finds, existence checks, account creation and
 * generic column updates.
 */
final class UserAccountRepository extends BaseRepository
{
    /** @param  array<int, string>  $fields */
    public function findByIdFields(int $id, array $fields): ?User
    {
        return User::query()->find($id, $fields);
    }

    /** @param  array<int, string>  $fields */
    public function findOrFailByIdFields(int $id, array $fields): User
    {
        return User::query()->findOrFail($id, $fields);
    }

    /**
     * The credential columns the login flow reads before verifying the
     * password.
     */
    public function findForLogin(string $username): ?User
    {
        return User::query()
            ->where('username', $username)
            ->first(['id', 'username', 'passhash', 'passhash_algo', 'secret', 'auth_key', 'enabled', 'status', 'two_step_secret', 'lang']);
    }

    /** @param  array<int, string>  $fields */
    public function findByEmail(string $email, array $fields = ['*']): ?User
    {
        return User::query()->where('email', $email)->first($fields);
    }

    public function findDisabledByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->where('enabled', false)->first();
    }

    public function existsByEmail(string $email): bool
    {
        return User::query()->where('email', $email)->exists();
    }

    public function existsByUsername(string $username): bool
    {
        return User::query()->where('username', $username)->exists();
    }

    public function findOrFailById(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    public function countUsers(): int
    {
        return User::query()->count();
    }

    public function countByIp(string $ip): int
    {
        return User::query()->where('ip', $ip)->count();
    }

    public function existsConfirmedById(int $id): bool
    {
        return User::query()->where('id', $id)->where('status', UserStatus::CONFIRMED->value)->exists();
    }

    /** @param  array<int, string>  $fields */
    public function findConfirmedById(int $id, array $fields, bool $lockForUpdate = false): ?User
    {
        $query = User::query()
            ->where('id', $id)
            ->where('status', UserStatus::CONFIRMED->value);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first($fields);
    }

    /** @param  array<string, mixed>  $attributes */
    public function createUser(array $attributes): User
    {
        $id = User::query()->insertGetId($attributes);

        return User::query()->findOrFail($id);
    }

    /** @param  array<string, mixed>  $fields */
    public function updateById(int $id, array $fields): int
    {
        $result = User::query()->where('id', $id)->update($fields);
        UserPartitionSync::sync($id, $fields);
        if ($result > 0 && array_key_exists('enabled', $fields)) {
            // The passkey lookup caches the user row (enabled flag
            // included) for an hour — an automatic ban must reject
            // announces immediately, not after the TTL.
            Cache::clearUser($id);
        }

        return $result;
    }

    /**
     * CAS update gated on the current status (e.g. confirm only while
     * still PENDING).
     *
     * @param  array<string, mixed>  $fields
     */
    public function updateByIdAndStatus(int $id, int|string $status, array $fields): int
    {
        $result = User::query()->where('id', $id)->where('status', $status)->update($fields);
        // Mirrored unconditionally like every delta-free writer: a lost
        // CAS race updates zero users rows, and the partition upsert is a
        // same-value rewrite for the columns that did not change.
        if ($result > 0) {
            UserPartitionSync::sync($id, $fields);
            if (array_key_exists('enabled', $fields)) {
                Cache::clearUser($id);
            }
        }

        return $result;
    }

    public function incrementAuthVersion(int $id): int
    {
        return User::query()->where('id', $id)->increment('auth_version');
    }

    /**
     * @param  array<int, int|string>  $ids
     * @param  array<int, string>  $fields
     * @return EloquentCollection<int, User>
     */
    public function listByIds(array $ids, array $fields): EloquentCollection
    {
        return User::query()->whereIn('id', $ids)->get($fields);
    }

    /**
     * Partial-username match for the MeiliSearch owner filter (LIKE
     * %term%, same semantics as the SQL search path).
     *
     * @return array<int, int>
     */
    public function pluckIdsByUsernameLike(string $term): array
    {
        /** @var array<int, int> */
        return User::query()
            ->where('username', 'LIKE', '%'.addcslashes($term, '%_\\').'%')
            ->pluck('id')
            ->all();
    }
}
