<?php

declare(strict_types=1);

namespace Tests\Integration\Support;

use App\Models\User;
use App\Models\UserActivity;
use App\Models\UserPreference;
use App\Repositories\PageLayoutRepository;
use App\Repositories\UserRepository;
use App\Support\UserPartitionSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * M-03/B-02: query-builder updates on the users table bypass the
 * UserPartitionObserver, so repositories must mirror partitioned
 * columns through UserPartitionSync.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UserPartitionSyncTest extends TestCase
{
    use DatabaseTransactions;

    public function test_update_fields_mirrors_activity_columns(): void
    {
        $user = User::factory()->create();
        $stamp = '2026-10-26 12:00:00';

        app(UserRepository::class)->updateFields($user->id, ['last_access' => $stamp]);

        $this->assertSame(
            $stamp,
            UserActivity::query()->where('user_id', $user->id)->value('last_access')?->toDateTimeString()
        );
    }

    public function test_update_fields_mirrors_preference_columns(): void
    {
        $user = User::factory()->create();

        app(UserRepository::class)->updateFields($user->id, ['signature' => 'sig-text']);

        $this->assertSame('sig-text', UserPreference::query()->where('user_id', $user->id)->value('signature'));
    }

    public function test_update_fields_ignores_unpartitioned_columns(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->where('user_id', $user->id)->delete();

        app(UserRepository::class)->updateFields($user->id, ['username' => 'renamed-'.$user->id]);

        $this->assertSame(0, UserPreference::query()->where('user_id', $user->id)->count());
    }

    public function test_sync_updates_existing_partition_row(): void
    {
        $user = User::factory()->create();
        UserPreference::query()->updateOrCreate(['user_id' => $user->id], ['signature' => 'first']);

        UserPartitionSync::sync($user->id, ['signature' => 'second']);

        $this->assertSame('second', UserPreference::query()->where('user_id', $user->id)->value('signature'));
        $this->assertSame(1, UserPreference::query()->where('user_id', $user->id)->count());
    }

    public function test_page_layout_update_user_mirrors_columns(): void
    {
        $user = User::factory()->create();
        $stamp = '2026-10-26 13:00:00';

        app(PageLayoutRepository::class)->updateUser($user->id, [
            'last_access' => $stamp,
            'page' => 'browse',
        ]);

        $this->assertSame(
            $stamp,
            UserActivity::query()->where('user_id', $user->id)->value('last_access')?->toDateTimeString()
        );
        $this->assertSame('browse', UserPreference::query()->where('user_id', $user->id)->value('page'));
    }

    public function test_sync_ignores_missing_parent_user(): void
    {
        UserPartitionSync::sync(999999, ['last_access' => '2026-10-26 13:00:00']);

        $this->assertSame(0, UserActivity::query()->where('user_id', 999999)->count());
    }

    public function test_update_user_tolerates_user_deleted_mid_request(): void
    {
        $user = User::factory()->create();
        $userId = $user->id;

        // Mid-request deletion (staff deleting an account while the user
        // still has in-flight requests): the query-builder delete bypasses
        // the partition observer, but ON DELETE CASCADE strips the
        // partition rows, so the mirror upsert falls through to an insert
        // whose parent users row is already gone.
        DB::table('users')->where('id', $userId)->delete();

        app(PageLayoutRepository::class)->updateUser($userId, ['last_access' => '2026-10-26 13:00:00']);

        $this->assertSame(0, UserActivity::query()->where('user_id', $userId)->count());
    }

    public function test_sync_batch_mirrors_seed_stat_columns_per_user(): void
    {
        /** @var User $first */
        $first = User::factory()->create();
        /** @var User $second */
        $second = User::factory()->create();
        $rows = [
            ['id' => $first->id, 'seed_points_per_hour' => 11.5, 'seeding_torrent_count' => 3, 'seedtime' => 99],
            ['id' => $second->id, 'seed_points_per_hour' => 7.0, 'seeding_torrent_count' => 1, 'seedtime' => 55],
        ];

        UserPartitionSync::syncBatch($rows);

        $firstStats = \DB::table('user_seed_stats')->where('user_id', $first->id)->first();
        $secondStats = \DB::table('user_seed_stats')->where('user_id', $second->id)->first();
        $this->assertNotNull($firstStats);
        $this->assertNotNull($secondStats);
        $this->assertEquals(11.5, (float) $firstStats->seed_points_per_hour);
        $this->assertSame(3, (int) $firstStats->seeding_torrent_count);
        $this->assertEquals(7.0, (float) $secondStats->seed_points_per_hour);
    }

    public function test_sync_delta_adds_to_existing_partition_value(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        \DB::table('user_seed_stats')->updateOrInsert(['user_id' => $user->id], ['seed_points' => 100]);

        UserPartitionSync::syncDelta($user->id, 'seed_points', 12.5);
        UserPartitionSync::syncDelta($user->id, 'seed_points', -2.5);

        $this->assertEquals(110.0, (float) \DB::table('user_seed_stats')->where('user_id', $user->id)->value('seed_points'));
    }

    public function test_sync_delta_seeds_missing_partition_row_with_first_credit(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        \DB::table('user_seed_stats')->where('user_id', $user->id)->delete();

        UserPartitionSync::syncDelta($user->id, 'seed_points', 12.5);

        $this->assertEquals(12.5, (float) \DB::table('user_seed_stats')->where('user_id', $user->id)->value('seed_points'));

        UserPartitionSync::syncDelta($user->id, 'seed_points', 2.0);

        $this->assertEquals(14.5, (float) \DB::table('user_seed_stats')->where('user_id', $user->id)->value('seed_points'));
    }

    public function test_sync_delta_ignores_non_partitioned_column(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        UserPartitionSync::syncDelta($user->id, 'seedbonus', 50);

        $this->assertNotEquals(50.0, (float) \DB::table('user_seed_stats')->where('user_id', $user->id)->value('seed_points'));
    }

    public function test_sync_mass_update_applies_constraint_on_partition_table(): void
    {
        /** @var User $stale */
        $stale = User::factory()->create();
        /** @var User $fresh */
        $fresh = User::factory()->create();
        \DB::table('user_seed_stats')->updateOrInsert(['user_id' => $stale->id], ['seed_points_updated_at' => '2020-01-01 00:00:00', 'seeding_torrent_count' => 5]);
        \DB::table('user_seed_stats')->updateOrInsert(['user_id' => $fresh->id], ['seed_points_updated_at' => '2030-01-01 00:00:00', 'seeding_torrent_count' => 5]);

        UserPartitionSync::syncMassUpdate(['seeding_torrent_count' => 0], function ($query): void {
            $query->where('seed_points_updated_at', '<', '2025-01-01 00:00:00');
        });

        $this->assertSame(0, (int) \DB::table('user_seed_stats')->where('user_id', $stale->id)->value('seeding_torrent_count'));
        $this->assertSame(5, (int) \DB::table('user_seed_stats')->where('user_id', $fresh->id)->value('seeding_torrent_count'));
    }
}
