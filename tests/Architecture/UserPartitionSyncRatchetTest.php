<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * Deep-audit №2: query-builder writes to the `users` table fire no
 * Eloquent events, so UserPartitionObserver never sees them — unless the
 * writer mirrors the write through UserPartitionSync, the vertical
 * partition tables (user_preferences / user_activity / user_seed_stats)
 * silently go stale.
 *
 * Ratchet: every repository file that writes to the users table must
 * reference UserPartitionSync. Files whose writes are provably confined
 * to non-partitioned core columns are allowlisted with the columns they
 * write — extending those writes to a partitioned column must re-add the
 * sync call first.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class UserPartitionSyncRatchetTest extends TestCase
{
    private const REPOSITORIES_DIR = __DIR__.'/../../app/Repositories';

    /**
     * Files writing only non-partitioned core columns — each entry must
     * name the columns so a reviewer can re-verify the exemption.
     */
    private const ALLOWLIST = [
        // warned/warneduntil (bulk unwarn), status/editsecret (confirm)
        'UserModerationRepository.php',
        'UserModerationAccountCommand.php',
        'UserModerationCommentCommand.php',
        // writes target the invites/torrents tables, not users columns
        'InviteRepository.php',
        'TorrentUploadRepository.php',
        'UserDetailRepository.php',
    ];

    public function test_users_table_writers_reference_partition_sync(): void
    {
        $offenders = [];
        foreach (glob(self::REPOSITORIES_DIR.'/*.php') ?: [] as $path) {
            $source = file_get_contents($path);
            if ($source === false) {
                continue;
            }
            $writesUsers = preg_match('/User::query\(\)[^;]{0,400}?->(update|upsert|increment|decrement)\(/s', $source)
                || preg_match("/DB::table\('users'\)[^;]{0,400}?->(update|upsert|insert|increment|decrement)\(/s", $source);
            if (! $writesUsers) {
                continue;
            }
            if (str_contains($source, 'UserPartitionSync')) {
                continue;
            }
            if (in_array(basename($path), self::ALLOWLIST, true)) {
                continue;
            }
            $offenders[] = basename($path);
        }

        $this->assertSame(
            [],
            $offenders,
            "Repositories writing to the users table without UserPartitionSync:\n".implode("\n", $offenders)
            ."\nMirror the write through UserPartitionSync::sync/syncBatch/syncDelta/syncMassUpdate,"
            .' or allowlist the file here with the non-partitioned columns it writes.'
        );
    }

    public function test_allowlist_entries_still_exist(): void
    {
        foreach (self::ALLOWLIST as $file) {
            $this->assertFileExists(
                self::REPOSITORIES_DIR.'/'.$file,
                "Allowlisted repository {$file} no longer exists — drop it from the allowlist."
            );
        }
    }
}
