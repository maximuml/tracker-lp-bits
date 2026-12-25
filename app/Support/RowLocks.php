<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Take the row locks a write needs before its first insert.
 *
 * Inserting a child row takes shared locks on its foreign-key parents;
 * updating the same parents later upgrades them, and two concurrent
 * writers deadlock. Every caller locks tables and ids in the same order.
 */
final class RowLocks
{
    public const ATTEMPTS = 3;

    private const ORDER = ['users', 'forums', 'topics', 'torrents', 'offers', 'requests'];

    /**
     * @param  array<value-of<self::ORDER>, int|list<int>>  $rows  table => ids
     */
    public static function acquire(array $rows): void
    {
        foreach (self::ORDER as $table) {
            if (isset($rows[$table])) {
                DB::table($table)->whereIn('id', (array) $rows[$table])->orderBy('id')->lockForUpdate()->pluck('id');
            }
        }
    }
}
