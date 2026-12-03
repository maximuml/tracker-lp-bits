<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Announce;

use App\DTOs\Announce\AnnounceUser;
use App\DTOs\AnnounceRequestDto;
use App\Exceptions\TrackerException;
use App\Exceptions\TrackerWarningException;
use App\Models\Torrent;
use App\Models\User;
use App\Services\Announce\PeerLifecycle;
use App\Services\TorrentStatsService;
use App\Support\Cache;
use App\Support\Logger;
use App\ValueObjects\InfoHash;
use App\ValueObjects\Passkey;
use App\ValueObjects\PeerId;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use stdClass;
use Tests\Attributes\TestCategory;
use Tests\Support\FakePeerLimitGuard;
use Tests\TestCase;

/**
 * PeerLifecycle: new-peer insert, update, and stopped transitions against
 * the real peers/snatched tables.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class PeerLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private FakePeerLimitGuard $limitGuard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limitGuard = new FakePeerLimitGuard;
        defined('TIMENOW') || define('TIMENOW', time());
    }

    protected function tearDown(): void
    {
        Cache::clearSettings();
        parent::tearDown();
    }

    private const PEER_ID = '-qB4500-abcdefghijk0';

    private function makeDto(
        ?string $event = null,
        int $left = 500,
        int $uploaded = 100,
        int $downloaded = 50,
        string $peerId = self::PEER_ID,
        string $ip = '10.0.0.1',
        ?string $ipv6 = null,
    ): AnnounceRequestDto {
        return new AnnounceRequestDto(
            passkey: Passkey::fromString(str_repeat('a', 32)),
            infoHash: InfoHash::fromBinary(str_repeat("\x00", 20)),
            peerId: PeerId::fromBinary($peerId),
            port: 6881,
            uploaded: $uploaded,
            downloaded: $downloaded,
            left: $left,
            event: $event,
            numWant: 50,
            compact: false,
            ipv4: $ip,
            ipv6: $ipv6,
            ip: $ip,
            userAgent: 'qBittorrent/4.5.0',
        );
    }

    private function makeUser(): User
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => 1]);

        return $user;
    }

    private function makeTorrent(User $user): Torrent
    {
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->owner($user)->create(['size' => 10000]);

        return $torrent;
    }

    private function peerRow(Torrent $torrent, User $user): stdClass
    {
        $row = DB::table('peers')->where('torrent', $torrent->id)->where('userid', $user->id)->first();
        $this->assertNotNull($row);

        return $row;
    }

    private function snatchRow(Torrent $torrent, User $user): stdClass
    {
        $row = DB::table('snatched')->where('torrentid', $torrent->id)->where('userid', $user->id)->first();
        $this->assertNotNull($row);

        return $row;
    }

    /** @return array<string, mixed> */
    private function torrentRow(Torrent $torrent): array
    {
        $row = $torrent->getAttributes();
        $row['ts'] = time();

        return $row;
    }

    private function userRow(User $user): AnnounceUser
    {
        return AnnounceUser::fromRow($user->getAttributes());
    }

    private function dt(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function insertPeer(User $user, Torrent $torrent, int $seeder = 0, string $peerId = self::PEER_ID, string $ip = '10.0.0.1'): int
    {
        return (int) DB::table('peers')->insertGetId([
            'torrent' => $torrent->id,
            'userid' => $user->id,
            'peer_id' => $peerId,
            'ip' => $ip,
            'port' => 6881,
            'uploaded' => 0,
            'downloaded' => 0,
            'to_go' => 500,
            'seeder' => $seeder,
            'started' => $this->dt(),
            'last_action' => $this->dt(),
            'prev_action' => $this->dt(),
            'agent' => 'qBittorrent/4.5.0',
            'passkey' => $user->passkey,
        ]);
    }

    private function insertSnatch(User $user, Torrent $torrent, int $finished = 0): int
    {
        return (int) DB::table('snatched')->insertGetId([
            'torrentid' => $torrent->id,
            'userid' => $user->id,
            'ip' => '10.0.0.1',
            'port' => 6881,
            'uploaded' => 0,
            'downloaded' => 0,
            'to_go' => 500,
            'finished' => $finished,
            'startdat' => $this->dt(),
            'last_action' => $this->dt(),
        ]);
    }

    public function test_process_inserts_new_peer_and_snatch(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);

        $lifecycle = new PeerLifecycle($this->makeDto(), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $this->assertNull($lifecycle->findSelf());

        $result = $lifecycle->process(100, 50, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(100, (int) $peer->uploaded);
        $this->assertSame(50, (int) $peer->downloaded);
        $this->assertSame(500, (int) $peer->to_go);
        $this->assertSame(6881, (int) $peer->port);
        $this->assertSame(0, (int) $peer->seeder);
        $this->assertSame(50, (int) $peer->downloadoffset);
        $this->assertSame(100, (int) $peer->uploadoffset);
        $this->assertSame('10.0.0.1', $peer->ipv4);
        $this->assertSame('qBittorrent/4.5.0', $peer->agent);

        $snatch = $this->snatchRow($torrent, $user);
        $this->assertSame(100, (int) $snatch->uploaded);
        $this->assertSame(50, (int) $snatch->downloaded);
        $this->assertSame(500, (int) $snatch->to_go);

        $this->assertArrayHasKey('leechers', $result->torrentUpdate);
        $this->assertArrayNotHasKey('seeders', $result->torrentUpdate);
        $this->assertSame('leechers + 1', $result->torrentUpdate['leechers']->getValue(DB::connection()->getQueryGrammar()));
        $this->assertNotNull($result->snatchInfo);
    }

    public function test_process_inserts_seeder_peer(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $result = $lifecycle->process(100, 0, 'seedtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(1, (int) $peer->seeder);
        $this->assertSame(0, (int) $peer->to_go);
        $this->assertArrayHasKey('seeders', $result->torrentUpdate);
        $this->assertArrayNotHasKey('leechers', $result->torrentUpdate);
        $this->assertSame('seeders + 1', $result->torrentUpdate['seeders']->getValue(DB::connection()->getQueryGrammar()));
    }

    public function test_process_skips_insert_for_stopped_event_without_peer(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);

        $lifecycle = new PeerLifecycle($this->makeDto('stopped'), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->process(0, 0, 'leechtime', 0, 0);

        $this->assertSame(0, DB::table('peers')->where('torrent', $torrent->id)->count());
        $this->assertSame(0, DB::table('snatched')->where('torrentid', $torrent->id)->count());
    }

    public function test_process_updates_existing_peer_and_snatch(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 600, 300), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $this->assertNotNull($lifecycle->findSelf());
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $result = $lifecycle->process(600, 300, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(600, (int) $peer->uploaded);
        $this->assertSame(300, (int) $peer->downloaded);
        $this->assertSame(400, (int) $peer->to_go);
        $this->assertSame(0, (int) $peer->seeder);

        $snatch = $this->snatchRow($torrent, $user);
        $this->assertSame(600, (int) $snatch->uploaded);
        $this->assertSame(300, (int) $snatch->downloaded);
        $this->assertSame(400, (int) $snatch->to_go);
        $this->assertSame(60, (int) $snatch->leechtime);

        // Seeder flag unchanged → no counter migration.
        $this->assertArrayNotHasKey('seeders', $result->torrentUpdate);
        $this->assertArrayNotHasKey('leechers', $result->torrentUpdate);
    }

    public function test_process_update_migrates_leecher_to_seeder(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent, seeder: 0);
        $this->insertSnatch($user, $torrent);

        // left=0 → isSeeder() → seeder flag flips to 1.
        $lifecycle = new PeerLifecycle($this->makeDto(null, 0, 600, 500), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $result = $lifecycle->process(600, 500, 'seedtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(1, (int) $peer->seeder);
        $this->assertArrayHasKey('seeders', $result->torrentUpdate);
        $this->assertArrayHasKey('leechers', $result->torrentUpdate);
        $this->assertSame('seeders + 1', $result->torrentUpdate['seeders']->getValue(DB::connection()->getQueryGrammar()));
        $this->assertSame('GREATEST(leechers - 1, 0)', $result->torrentUpdate['leechers']->getValue(DB::connection()->getQueryGrammar()));
    }

    public function test_process_update_migrates_seeder_back_to_leecher(): void
    {
        // A peer that re-downloads (was seeding, now left > 0) must move
        // the other way: seeders floored at zero, leechers incremented.
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent, seeder: 1);
        $this->insertSnatch($user, $torrent);
        DB::table('peers')->where('torrent', $torrent->id)->update(['to_go' => 0]);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 300, 600, 500), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $result = $lifecycle->process(600, 500, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(0, (int) $peer->seeder);
        $this->assertSame('GREATEST(seeders - 1, 0)', $result->torrentUpdate['seeders']->getValue(DB::connection()->getQueryGrammar()));
        $this->assertSame('leechers + 1', $result->torrentUpdate['leechers']->getValue(DB::connection()->getQueryGrammar()));
    }

    public function test_process_completed_event_marks_snatch_finished(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto('completed', 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $result = $lifecycle->process(600, 500, 'leechtime', 60, 0);

        $snatch = $this->snatchRow($torrent, $user);
        $this->assertSame(1, (int) $snatch->finished);
        $this->assertNotNull($snatch->completedat);
        $this->assertArrayHasKey('times_completed', $result->torrentUpdate);
        $this->assertSame('times_completed + 1', $result->torrentUpdate['times_completed']->getValue(DB::connection()->getQueryGrammar()));
        $this->assertNotNull($this->peerRow($torrent, $user)->finishedat);
    }

    public function test_process_completed_is_idempotent_when_already_finished(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent, finished: 1);

        $lifecycle = new PeerLifecycle($this->makeDto('completed', 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $result = $lifecycle->process(600, 500, 'leechtime', 60, 0);

        $this->assertArrayNotHasKey('times_completed', $result->torrentUpdate);
    }

    public function test_process_stopped_deletes_leecher_peer(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto('stopped', 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $result = $lifecycle->process(600, 500, 'leechtime', 60, 0);

        $this->assertSame(0, DB::table('peers')->where('torrent', $torrent->id)->count());
        $this->assertArrayHasKey('leechers', $result->torrentUpdate);
        $this->assertArrayNotHasKey('seeders', $result->torrentUpdate);
        $this->assertSame('GREATEST(leechers - 1, 0)', $result->torrentUpdate['leechers']->getValue(DB::connection()->getQueryGrammar()));
    }

    public function test_process_stopped_deletes_seeder_peer(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent, seeder: 1);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto('stopped', 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $result = $lifecycle->process(600, 500, 'seedtime', 60, 0);

        $this->assertSame(0, DB::table('peers')->where('torrent', $torrent->id)->count());
        $this->assertArrayHasKey('seeders', $result->torrentUpdate);
        $this->assertArrayNotHasKey('leechers', $result->torrentUpdate);
        $this->assertSame('GREATEST(seeders - 1, 0)', $result->torrentUpdate['seeders']->getValue(DB::connection()->getQueryGrammar()));
    }

    public function test_process_ignores_duplicate_peer_insert(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);

        $lifecycle = new PeerLifecycle($this->makeDto(), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->process(100, 50, 'leechtime', 60, 0);

        $lifecycle2 = new PeerLifecycle($this->makeDto(), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle2->process(100, 50, 'leechtime', 60, 0);

        $this->assertSame(1, DB::table('peers')->where('torrent', $torrent->id)->where('userid', $user->id)->count());
    }

    public function test_new_peer_updates_existing_snatch_row(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $snatchId = $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 200), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->process(100, 50, 'leechtime', 60, 0);

        $this->assertSame(1, DB::table('snatched')->where('torrentid', $torrent->id)->where('userid', $user->id)->count());
        $row = DB::table('snatched')->where('id', $snatchId)->first();
        $this->assertNotNull($row);
        $this->assertSame(200, (int) $row->to_go);
    }

    public function test_second_leech_location_is_rejected(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent, seeder: 0, peerId: '-qB4500-zzzzzzzzzzz0', ip: '10.0.0.2');

        $lifecycle = new PeerLifecycle($this->makeDto(), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);

        $this->expectException(TrackerException::class);
        $lifecycle->process(100, 50, 'leechtime', 60, 0);
    }

    public function test_fourth_seed_location_is_rejected(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        foreach (['10.0.0.2', '10.0.0.3', '10.0.0.4'] as $i => $ip) {
            $this->insertPeer($user, $torrent, seeder: 1, peerId: '-qB4500-zzzzzzzzzzz'.$i, ip: $ip);
        }

        $lifecycle = new PeerLifecycle($this->makeDto(null, 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);

        $this->expectException(TrackerException::class);
        $lifecycle->process(100, 0, 'seedtime', 60, 0);
    }

    public function test_find_self_returns_peer_with_computed_fields(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $peerId = $this->insertPeer($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto(), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $self = $lifecycle->findSelf();

        $this->assertNotNull($self);
        $this->assertSame($peerId, (int) $self['id']);
        $this->assertArrayHasKey('announcetime', $self);
        $this->assertArrayHasKey('prevts', $self);
        $this->assertGreaterThanOrEqual(0, $self['announcetime']);
    }

    public function test_find_self_computes_exact_announcetime_and_prevts(): void
    {
        // announcetime drives the seedtime/leechtime accumulation — the
        // ternary and subtraction in applySelfRow must produce the exact
        // elapsed seconds, not zero and not a sign-flipped value.
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $peerId = $this->insertPeer($user, $torrent);
        // Anchor to the TIMENOW constant, not time(): the constant is
        // frozen whenever the first test in the process defines it, so a
        // wall-clock anchor drifts by the suite runtime in CI.
        $lastAction = TIMENOW - 120;
        $prevAction = TIMENOW - 300;
        DB::table('peers')->where('id', $peerId)->update([
            'last_action' => date('Y-m-d H:i:s', $lastAction),
            'prev_action' => date('Y-m-d H:i:s', $prevAction),
        ]);

        $lifecycle = new PeerLifecycle($this->makeDto(), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $self = $lifecycle->findSelf();

        $this->assertNotNull($self);
        $this->assertSame(120, $self['announcetime']);
        $this->assertSame(strtotime(date('Y-m-d H:i:s', $prevAction)), $self['prevts']);
    }

    public function test_find_self_without_prev_action_yields_zero_prevts(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $peerId = $this->insertPeer($user, $torrent);
        DB::table('peers')->where('id', $peerId)->update(['prev_action' => null]);

        $lifecycle = new PeerLifecycle($this->makeDto(), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $self = $lifecycle->findSelf();

        $this->assertNotNull($self);
        $this->assertSame(0, $self['prevts']);
    }

    public function test_new_peer_records_ipv6(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);

        $lifecycle = new PeerLifecycle($this->makeDto(ipv6: '2001:db8::1'), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->process(100, 50, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame('2001:db8::1', $peer->ipv6);
    }

    public function test_snatch_update_accumulates_no_seeder_leech_time(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 600, 300), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $lifecycle->process(600, 300, 'leechtime', 60, 120);

        $snatch = $this->snatchRow($torrent, $user);
        $this->assertSame(120, (int) $snatch->leech_time_no_seeder);
    }

    public function test_process_update_never_regresses_peer_counters(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $peerId = $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);
        DB::table('peers')->where('id', $peerId)->update(['uploaded' => 5000, 'downloaded' => 2000]);

        // Client reports lower cumulative counters — the stored peer row
        // must keep the high-water mark so the same bytes cannot be
        // re-credited as a fresh delta on the next announce.
        $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 100, 50), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $lifecycle->process(0, 0, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(5000, (int) $peer->uploaded);
        $this->assertSame(2000, (int) $peer->downloaded);
        $this->assertSame(400, (int) $peer->to_go);
    }

    public function test_apply_locked_self_uses_locked_row_as_counter_baseline(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $peerId = $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 600, 300), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();

        // Simulate a concurrent announce that already moved the counters —
        // the locked row must replace the stale pre-lock snapshot, so the
        // reported 600 does not overwrite the stored 1000.
        DB::table('peers')->where('id', $peerId)->update(['uploaded' => 1000, 'downloaded' => 700]);
        $lockedRow = (array) DB::table('peers')->where('id', $peerId)->first();
        $lifecycle->applyLockedSelf($lockedRow);
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $lifecycle->process(0, 0, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(1000, (int) $peer->uploaded);
        $this->assertSame(700, (int) $peer->downloaded);
    }

    public function test_same_ip_seeder_is_warned(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent, seeder: 1, peerId: '-qB4500-zzzzzzzzzzz0', ip: '10.0.0.1');

        $lifecycle = new PeerLifecycle($this->makeDto(null, 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);

        try {
            $lifecycle->process(100, 0, 'seedtime', 60, 0);
            $this->fail('Expected tracker warning');
        } catch (TrackerWarningException) {
            $this->assertSame([
                [
                    'message' => 'You cannot seed the same torrent in the same location from more than 1 client.',
                    'interval' => 300,
                ],
            ], $this->limitGuard->warnCalls());
        }
    }

    public function test_apply_locked_self_null_takes_new_peer_path(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $peerId = $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);
        DB::table('peers')->where('id', $peerId)->update(['uploaded' => 777, 'to_go' => 333]);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 600, 300), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();

        // The peer vanished between findSelf() and the row lock — the
        // lifecycle must take the new-peer path, which short-circuits on
        // isPeerExist() and leaves the existing row untouched.
        $lifecycle->applyLockedSelf(null);
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $lifecycle->process(0, 0, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(777, (int) $peer->uploaded);
        $this->assertSame(333, (int) $peer->to_go);
    }

    public function test_process_update_treats_missing_stored_counters_as_zero(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 0, 0), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $self = $lifecycle->findSelf();
        $this->assertNotNull($self);
        unset($self['uploaded'], $self['downloaded']);
        $lifecycle->applyLockedSelf($self);
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $lifecycle->process(0, 0, 'leechtime', 60, 0);

        $peer = $this->peerRow($torrent, $user);
        $this->assertSame(0, (int) $peer->uploaded);
        $this->assertSame(0, (int) $peer->downloaded);
    }

    public function test_process_update_refreshes_peer_ip(): void
    {
        $user = $this->makeUser();
        $torrent = $this->makeTorrent($user);
        $this->insertPeer($user, $torrent);
        $this->insertSnatch($user, $torrent);

        $lifecycle = new PeerLifecycle($this->makeDto(ip: '10.9.9.9'), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
        $lifecycle->findSelf();
        $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
        $lifecycle->process(100, 50, 'leechtime', 60, 0);

        $this->assertSame('10.9.9.9', $this->peerRow($torrent, $user)->ip);
    }

    public function test_counter_regression_is_logged(): void
    {
        $log = $this->withLogCapture(function (): void {
            $user = $this->makeUser();
            $torrent = $this->makeTorrent($user);
            $this->insertPeer($user, $torrent);
            $this->insertSnatch($user, $torrent);
            DB::table('peers')->where('torrent', $torrent->id)->where('userid', $user->id)
                ->update(['uploaded' => 5000, 'downloaded' => 100]);

            // uploaded regresses (100 < 5000) while downloaded progresses
            // (200 > 100) — either counter moving backwards must log.
            $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 100, 200), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
            $lifecycle->findSelf();
            $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
            $lifecycle->process(0, 0, 'leechtime', 60, 0);
        });

        $this->assertStringContainsString('counter regression', $log);
    }

    public function test_equal_counters_do_not_log_regression(): void
    {
        $log = $this->withLogCapture(function (): void {
            $user = $this->makeUser();
            $torrent = $this->makeTorrent($user);
            $this->insertPeer($user, $torrent);
            $this->insertSnatch($user, $torrent);
            DB::table('peers')->where('torrent', $torrent->id)->where('userid', $user->id)
                ->update(['uploaded' => 5000, 'downloaded' => 2000]);

            $lifecycle = new PeerLifecycle($this->makeDto(null, 400, 5000, 2000), $this->torrentRow($torrent), $this->userRow($user), $this->dt(), app(TorrentStatsService::class), $this->limitGuard);
            $lifecycle->findSelf();
            $lifecycle->setSnatchInfo(app(TorrentStatsService::class)->getSnatchInfo($torrent->id, $user->id));
            $lifecycle->process(0, 0, 'leechtime', 60, 0);
        });

        $this->assertStringNotContainsString('counter regression', $log);
    }

    /**
     * Run $callback with Logger pointed at a fresh temp directory and
     * return everything written to the nexus log during the callback.
     */
    private function withLogCapture(callable $callback): string
    {
        $dir = sys_get_temp_dir().'/peerlog-'.bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);

        $previous = getenv('NEXUS_LOG_DIR');
        putenv('NEXUS_LOG_DIR='.$dir);
        $this->resetLoggerFilePathCache();
        try {
            $callback();
            $logFile = Logger::filePath();

            return is_file($logFile) ? (string) file_get_contents($logFile) : '';
        } finally {
            if ($previous === false) {
                putenv('NEXUS_LOG_DIR');
            } else {
                putenv('NEXUS_LOG_DIR='.$previous);
            }
            $this->resetLoggerFilePathCache();
        }
    }

    private function resetLoggerFilePathCache(): void
    {
        (new ReflectionProperty(Logger::class, 'filePaths'))->setValue(null, []);
    }
}
