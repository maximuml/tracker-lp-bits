<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Models\Peer;
use App\Models\Torrent;
use App\Models\User;
use App\Services\TorrentStatsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Covers the peer statistics helpers of TorrentStatsService: exact
 * upload/download speed arithmetic (including the degenerate zero-second
 * floor and the nullable started/last_action fallback), download progress
 * percentage, share-ratio branches, and formatPeers decorations through
 * listPeers against real peer rows.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class TorrentStatsServiceTest extends TestCase
{
    use DatabaseTransactions;

    private TorrentStatsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(TorrentStatsService::class);
    }

    /** @param array<string, mixed> $attributes */
    private function makePeer(array $attributes): Peer
    {
        $peer = new Peer;
        foreach ($attributes as $key => $value) {
            $peer->setAttribute($key, $value);
        }

        return $peer;
    }

    public function test_get_peer_upload_speed_exact_value(): void
    {
        $started = new Carbon('2024-01-01 00:00:00');
        $peer = $this->makePeer([
            'uploaded' => 2000,
            'uploadoffset' => 1000,
            'started' => $started,
            'last_action' => $started->copy()->addSeconds(10),
        ]);

        // diff 1000 bytes over 10 seconds => 100 B/s
        $this->assertSame('0.10 KB/s', $this->service->getPeerUploadSpeed($peer));
    }

    public function test_get_peer_upload_speed_floors_zero_elapsed_seconds(): void
    {
        $started = new Carbon('2024-01-01 00:00:00');
        $peer = $this->makePeer([
            'uploaded' => 2000,
            'uploadoffset' => 1000,
            'started' => $started,
            'last_action' => $started->copy(),
        ]);

        // zero elapsed seconds floor to 1 => diff 1000 over 1 second
        $this->assertSame('0.98 KB/s', $this->service->getPeerUploadSpeed($peer));
    }

    public function test_get_peer_upload_speed_falls_back_when_started_null(): void
    {
        $peer = $this->makePeer([
            'uploaded' => 2000,
            'uploadoffset' => 1000,
            'started' => null,
            'last_action' => new Carbon('2024-01-01 00:00:00'),
        ]);

        $this->assertSame('0.98 KB/s', $this->service->getPeerUploadSpeed($peer));
    }

    public function test_get_peer_upload_speed_falls_back_when_last_action_null(): void
    {
        $peer = $this->makePeer([
            'uploaded' => 2000,
            'uploadoffset' => 1000,
            'started' => new Carbon('2024-01-01 00:00:00'),
            'last_action' => null,
        ]);

        $this->assertSame('0.98 KB/s', $this->service->getPeerUploadSpeed($peer));
    }

    public function test_get_peer_download_speed_for_leecher_exact_value(): void
    {
        $started = new Carbon('2024-01-01 00:00:00');
        $peer = $this->makePeer([
            'downloaded' => 2000,
            'downloadoffset' => 1000,
            'seeder' => false,
            'started' => $started,
            'last_action' => $started->copy()->addSeconds(10),
            'finishedat' => 0,
        ]);

        $this->assertSame('0.10 KB/s', $this->service->getPeerDownloadSpeed($peer));
    }

    public function test_get_peer_download_speed_for_seeder_uses_finish_time(): void
    {
        $started = new Carbon('2024-01-01 00:00:00');
        $peer = $this->makePeer([
            'downloaded' => 2000,
            'downloadoffset' => 0,
            'seeder' => true,
            'started' => $started,
            'last_action' => $started->copy()->addSeconds(100),
            'finishedat' => $started->copy()->addSeconds(10),
        ]);

        // seeder measures to finishedat: 2000 bytes over 10 seconds => 200 B/s
        $this->assertSame('0.20 KB/s', $this->service->getPeerDownloadSpeed($peer));
    }

    public function test_get_peer_download_speed_falls_back_when_started_null(): void
    {
        $peer = $this->makePeer([
            'downloaded' => 1000,
            'downloadoffset' => 0,
            'seeder' => false,
            'started' => null,
            'last_action' => null,
            'finishedat' => 0,
        ]);

        $this->assertSame('0.98 KB/s', $this->service->getPeerDownloadSpeed($peer));
    }

    public function test_get_download_progress_percentage(): void
    {
        $torrent = new Torrent;
        $torrent->setAttribute('size', 1000);
        $peer = $this->makePeer(['to_go' => 250]);
        $peer->setRelation('relative_torrent', $torrent);

        $this->assertSame('75.00%', $this->service->getDownloadProgress($peer));
    }

    public function test_share_ratio_branches(): void
    {
        $this->assertSame(2.0, $this->service->getShareRatio($this->makePeer(['uploaded' => 2000, 'downloaded' => 1000])));
        $this->assertSame('Infinity', $this->service->getShareRatio($this->makePeer(['uploaded' => 1000, 'downloaded' => 0])));
        $this->assertSame('---', $this->service->getShareRatio($this->makePeer(['uploaded' => 0, 'downloaded' => 0])));
        $this->assertSame(0.333, $this->service->getShareRatio($this->makePeer(['uploaded' => 1000, 'downloaded' => 3000])));
    }

    public function test_list_peers_decorates_rows_with_human_readable_fields(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create(['size' => 1000]);
        $started = new Carbon('2024-01-01 00:00:00');

        DB::table('peers')->insert([
            'torrent' => $torrent->id,
            'peer_id' => str_repeat('a', 20),
            'ip' => '127.0.0.1',
            'ipv4' => '127.0.0.1',
            'port' => 6881,
            'uploaded' => 2000,
            'downloaded' => 1000,
            'to_go' => 0,
            'started' => $started->toDateTimeString(),
            'last_action' => $started->copy()->addSeconds(10)->toDateTimeString(),
            'userid' => $user->id,
            'agent' => 'qBittorrent/4.5.0',
            'finishedat' => $started->copy()->addSeconds(10)->getTimestamp(),
            'downloadoffset' => 0,
            'uploadoffset' => 0,
            'passkey' => str_repeat('b', 32),
            'seeder' => 1,
        ]);

        DB::table('peers')->insert([
            'torrent' => $torrent->id,
            'peer_id' => str_repeat('c', 20),
            'ip' => '127.0.0.2',
            'ipv4' => '127.0.0.2',
            'port' => 6882,
            'uploaded' => 0,
            'downloaded' => 100,
            'to_go' => 900,
            'started' => null,
            'last_action' => null,
            'userid' => $user->id,
            'agent' => 'unknown',
            'finishedat' => 0,
            'downloadoffset' => 0,
            'uploadoffset' => 0,
            'passkey' => str_repeat('d', 32),
            'seeder' => 0,
        ]);

        $result = $this->service->listPeers($torrent->id);

        /** @var Collection<int, Peer> $seederList */
        $seederList = $result['seeder_list'];
        /** @var Collection<int, Peer> $leecherList */
        $leecherList = $result['leecher_list'];

        $seeder = $seederList->first();
        $this->assertNotNull($seeder);
        $this->assertSame('1.95 KB@0.20 KB/s', $seeder->getAttribute('upload_text'));
        $this->assertSame('0.98 KB@0.10 KB/s', $seeder->getAttribute('download_text'));
        $this->assertSame('100.00%', $seeder->getAttribute('download_progress'));
        $this->assertSame(2.0, $seeder->getAttribute('share_ratio'));
        $this->assertNotSame('', $seeder->getAttribute('connect_time_total'));
        $this->assertNotSame('', $seeder->getAttribute('last_action_human'));

        $leecher = $leecherList->first();
        $this->assertNotNull($leecher);
        // nullable started/last_action fall back to empty human strings
        $this->assertSame('', $leecher->getAttribute('connect_time_total'));
        $this->assertSame('', $leecher->getAttribute('last_action_human'));
        $this->assertSame('10.00%', $leecher->getAttribute('download_progress'));
    }
}
