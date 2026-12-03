<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors `users` writes into the vertical partition tables
 * (user_preferences / user_activity / user_seed_stats) for update
 * paths that bypass Eloquent model events — query-builder
 * `->update()` and `DB::table()` calls do not fire
 * UserPartitionObserver, so without this the partitions go stale.
 *
 * Single implementation shared by the observer (model writes) and
 * the repository call sites (builder writes).
 */
final class UserPartitionSync
{
    /**
     * Sync every partitioned column present in $fields for the user.
     * Non-partitioned keys and query expressions are skipped.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function sync(int $userId, array $fields): void
    {
        $grouped = [];
        foreach ($fields as $column => $value) {
            $table = User::$partitionedColumns[$column] ?? null;
            if ($table !== null && ! $value instanceof Expression) {
                $grouped[$table][$column] = $value;
            }
        }

        foreach ($grouped as $table => $data) {
            // Single atomic upsert — user_id is the PRIMARY KEY on all
            // three partition tables. updateOrInsert keeps the
            // dual-write to one statement (query budgets count it).
            try {
                DB::table($table)->updateOrInsert(['user_id' => $userId], $data);
            } catch (QueryException $e) {
                // The parent users row can vanish mid-request — staff
                // deleting an account while the user still has in-flight
                // page/SSE requests. ON DELETE CASCADE strips the
                // partition rows, the upsert falls through to an insert,
                // and the FK rejects it; the users-table update the sync
                // mirrors is itself a silent no-op for a missing user, so
                // the mirror write is moot as well. SQLSTATE 23000 also
                // covers a lost concurrent-insert race on user_id, where
                // the other request already wrote the row.
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }
    }
}
