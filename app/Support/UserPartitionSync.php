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
            // Native INSERT ... ON DUPLICATE KEY UPDATE — audit R4:
            // updateOrInsert is SELECT-then-write, so two concurrent
            // first writes of disjoint fields both chose INSERT, one lost
            // the user_id race and the 23000 handler swallowed it without
            // a retry, silently dropping that half of the fields. The
            // native upsert is one atomic statement; only the passed
            // columns are touched on conflict.
            try {
                DB::table($table)->upsert(
                    [array_merge(['user_id' => $userId], $data)],
                    ['user_id'],
                    array_keys($data),
                );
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

    /**
     * Mirror a batch users upsert — every row carries 'id' plus the
     * columns the job writes. Partitioned columns are regrouped per
     * table and upserted there keyed by user_id; non-partitioned keys
     * are ignored, so callers pass the row set unchanged.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function syncBatch(array $rows): void
    {
        $grouped = [];
        foreach ($rows as $row) {
            $userId = Cast::toInt(($row['id'] ?? 0));
            if ($userId <= 0) {
                continue;
            }
            foreach ($row as $column => $value) {
                $table = User::$partitionedColumns[$column] ?? null;
                if ($table !== null && ! $value instanceof Expression) {
                    $grouped[$table][$userId][$column] = $value;
                }
            }
        }

        foreach ($grouped as $table => $perUser) {
            $upsertRows = [];
            $updateColumns = [];
            foreach ($perUser as $userId => $data) {
                $upsertRows[] = array_merge(['user_id' => $userId], $data);
                foreach (array_keys($data) as $column) {
                    $updateColumns[$column] = true;
                }
            }
            try {
                DB::table($table)->upsert($upsertRows, ['user_id'], array_keys($updateColumns));
            } catch (QueryException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }
    }

    /**
     * Mirror an atomic delta write (`SET col = col + delta` on users).
     * Implemented as an upsert-delta: the update branch adds to the
     * existing mirror, the insert branch seeds it with the delta itself —
     * correct whenever the users column started at zero, which is the
     * only way a mirror row can be missing (registration/backfill create
     * no rows for fresh accounts, and those start at zero by schema).
     * A 23000 on the insert race means the user vanished mid-request,
     * exactly like in sync().
     */
    public static function syncDelta(int $userId, string $column, float|int $delta): void
    {
        $table = User::$partitionedColumns[$column] ?? null;
        if ($table === null) {
            return;
        }

        $grammar = DB::getQueryGrammar();
        $wrappedTable = $grammar->wrapTable($table);
        $wrappedColumn = $grammar->wrap($column);
        $sql = sprintf(
            'insert into %s (user_id, %s) values (?, ?) on duplicate key update %s = %s + ?',
            $wrappedTable,
            $wrappedColumn,
            $wrappedColumn,
            $wrappedColumn,
        );
        try {
            DB::statement($sql, [$userId, (float) $delta, (float) $delta]);
        } catch (QueryException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
    }

    /**
     * Mirror a mass update whose WHERE constrains columns that exist in
     * the partition table as well (they are mirrors of the same data).
     * $applyWhere receives the partition-table query builder and must
     * add the same constraints the users update used.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function syncMassUpdate(array $fields, callable $applyWhere): int
    {
        $grouped = [];
        foreach ($fields as $column => $value) {
            $table = User::$partitionedColumns[$column] ?? null;
            if ($table !== null && ! $value instanceof Expression) {
                $grouped[$table][$column] = $value;
            }
        }

        $total = 0;
        foreach ($grouped as $table => $data) {
            $query = DB::table($table);
            $applyWhere($query);
            $total += $query->update($data);
        }

        return $total;
    }
}
