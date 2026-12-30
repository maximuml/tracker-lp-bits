<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\Enums\BusinessType;
use App\Repositories\BookmarkRepository;
use App\Repositories\PeerRepository;
use App\Repositories\SnatchRepository;
use App\Repositories\TorrentDetailRepository;
use App\Repositories\TorrentDownloadRepository;
use App\Repositories\TorrentRepository;
use App\Services\TorrentBookmarkService;
use App\Support\Settings;
use App\Support\Torrent\TorrentStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\Support\FakeBonusLedgerService;
use Tests\TestCase;

/**
 * Unit tests for TorrentBookmarkService.
 *
 * Covers toggleBookmark (add/delete/cache invalidation) and
 * thankTorrent (invalid torrent, duplicate thanks, success).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class TorrentBookmarkServiceTest extends TestCase
{
    use DatabaseTransactions;

    private TorrentBookmarkService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BonusLedgerServiceInterface::class, new FakeBonusLedgerService);
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('bookmarks')->delete();
        DB::table('thanks')->delete();
        DB::table('torrents')->delete();
        DB::table('users')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        $this->service = new TorrentBookmarkService(new BookmarkRepository, new TorrentRepository(new TorrentDownloadRepository, new TorrentStatus(new PeerRepository, new SnatchRepository)), new TorrentDetailRepository, $this->app->make(BonusLedgerServiceInterface::class));
    }

    private function insertTorrent(int $id, int $owner = 10): void
    {
        // Ensure owner user exists
        $this->insertUser($owner);

        DB::table('torrents')->insert([
            'id' => $id,
            'owner' => $owner,
            'name' => 'Torrent '.$id,
            'info_hash' => str_repeat(chr(max(10, $id % 200 + 10)), 20),
            'filename' => 'test'.$id.'.torrent',
            'added' => now()->toDateTimeString(),
            'size' => 1024,
            'category' => 1,
            'visible' => 1,
            'banned' => 0,
            'type' => 0,
            'save_as' => 'test'.$id,
            'numfiles' => 1,
        ]);
    }

    private function insertUser(int $id): void
    {
        if (DB::table('users')->where('id', $id)->exists()) {
            return;
        }

        DB::table('users')->insert([
            'id' => $id,
            'username' => 'user'.$id,
            'email' => 'user'.$id.'@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => 'passkey'.$id,
            'class' => 1,
            'added' => now()->toDateTimeString(),
            'last_access' => now()->toDateTimeString(),
            'status' => 1,
            'enabled' => 1,
        ]);
    }

    // --- toggleBookmark ---

    public function test_toggle_bookmark_adds_when_not_exists(): void
    {
        $this->insertTorrent(100);
        $this->insertUser(1);

        $status = $this->service->toggleBookmark(1, 100);

        $this->assertSame('added', $status);
        $this->assertSame(1, DB::table('bookmarks')->count());
        $bookmark = DB::table('bookmarks')->first();
        $this->assertNotNull($bookmark);
        $this->assertSame(100, (int) $bookmark->torrentid);
        $this->assertSame(1, (int) $bookmark->userid);
    }

    public function test_toggle_bookmark_deletes_when_exists(): void
    {
        $this->insertTorrent(100);
        $this->insertUser(1);
        $this->service->toggleBookmark(1, 100);

        $status = $this->service->toggleBookmark(1, 100);

        $this->assertSame('deleted', $status);
        $this->assertSame(0, DB::table('bookmarks')->count());
    }

    public function test_toggle_bookmark_only_affects_specified_user(): void
    {
        $this->insertTorrent(100);
        $this->insertUser(1);
        $this->insertUser(2);

        $this->service->toggleBookmark(1, 100);
        $status = $this->service->toggleBookmark(2, 100);

        $this->assertSame('added', $status);
        $this->assertSame(2, DB::table('bookmarks')->count());
    }

    public function test_toggle_bookmark_only_affects_specified_torrent(): void
    {
        $this->insertTorrent(100);
        $this->insertTorrent(200);
        $this->insertUser(1);

        $this->service->toggleBookmark(1, 100);
        $status = $this->service->toggleBookmark(1, 200);

        $this->assertSame('added', $status);
        $this->assertSame(2, DB::table('bookmarks')->count());
    }

    public function test_toggle_bookmark_can_re_add_after_delete(): void
    {
        $this->insertTorrent(100);
        $this->insertUser(1);
        $this->service->toggleBookmark(1, 100);
        $this->service->toggleBookmark(1, 100);

        $status = $this->service->toggleBookmark(1, 100);

        $this->assertSame('added', $status);
        $this->assertSame(1, DB::table('bookmarks')->count());
    }

    // --- thankTorrent ---

    public function test_thank_torrent_throws_for_nonexistent_torrent(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid torrent id!');

        $this->service->thankTorrent(['id' => 1], 99999);
    }

    public function test_thank_torrent_throws_on_duplicate_thanks(): void
    {
        $this->insertTorrent(500);
        $this->insertUser(1);

        DB::table('thanks')->insert([
            'torrentid' => 500,
            'userid' => 1,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('You already said thanks!');

        $this->service->thankTorrent(['id' => 1], 500);
    }

    public function test_thank_torrent_rejects_self_thanks_without_paying(): void
    {
        $this->insertTorrent(502, 1);
        $this->insertUser(1);

        try {
            $this->service->thankTorrent(['id' => 1], 502);
            $this->fail('Expected self-thanks to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertSame('You cannot thank yourself!', $e->getMessage());
        }

        $this->assertSame(0, DB::table('thanks')->count());
        $this->assertSame(0, DB::table('bonus_logs')->count());
    }

    public function test_thank_torrent_succeeds_for_new_thanks(): void
    {
        $this->insertTorrent(501);
        $this->insertUser(1);

        $result = $this->service->thankTorrent(['id' => 1], 501);

        $this->assertSame(['torrentid' => 501, 'owner' => 10], $result);
        $this->assertSame(1, DB::table('thanks')->count());
        $thanks = DB::table('thanks')->first();
        $this->assertNotNull($thanks);
        $this->assertSame(501, (int) $thanks->torrentid);
        $this->assertSame(1, (int) $thanks->userid);
    }

    public function test_thank_torrent_awards_voter_and_owner(): void
    {
        $this->insertTorrent(503);
        $this->insertUser(1);
        DB::table('settings')->updateOrInsert(
            ['name' => 'bonus.receivethanks'],
            ['value' => '7']
        );
        Settings::resetCache();

        $this->service->thankTorrent(['id' => 1], 503);

        // saythanks 0.5 to the voter, seeded receivethanks 7 to the owner.
        $this->assertSame(0.5, (float) DB::table('users')->where('id', 1)->value('seedbonus'));
        $this->assertSame(7.0, (float) DB::table('users')->where('id', 10)->value('seedbonus'));
        $this->assertDatabaseHas('bonus_logs', [
            'uid' => 1,
            'business_type' => BusinessType::SAY_THANKS->value,
        ]);
        $this->assertDatabaseHas('bonus_logs', [
            'uid' => 10,
            'business_type' => BusinessType::RECEIVE_THANKS->value,
            'value' => 7,
        ]);
    }

    public function test_thank_torrent_with_null_user_uses_zero_id(): void
    {
        $this->insertTorrent(502);
        // Userid 0 has no users row — the FK violation is downgraded to a
        // warning by INSERT IGNORE, so the atomic insert reports "already
        // thanked" instead of raising QueryException.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('You already said thanks!');

        $this->service->thankTorrent(null, 502);
    }
}
