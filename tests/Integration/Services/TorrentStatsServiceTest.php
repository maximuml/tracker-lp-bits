<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Models\Peer;
use App\Models\Torrent;
use App\Services\TorrentStatsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Covers the peer statistics helpers of TorrentStatsService: upload/download
 * speed calculation, download progress percentage, and share-ratio branches.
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

    public function test_get_peer_upload_speed_uses_elapsed_seconds(): void
    {
        $peer = $this->makePeer([
            'uploaded' => 2000,
            'uploadoffset' => 1000,
            'started' => Carbon::now()->subSeconds(10),
            'last_action' => Carbon::now(),
        ]);

        $this->assertStringEndsWith('/s', $this->service->getPeerUploadSpeed($peer));
    }

    public function test_get_peer_download_speed_for_leecher(): void
    {
        $peer = $this->makePeer([
            'downloaded' => 2000,
            'downloadoffset' => 1000,
            'seeder' => false,
            'started' => Carbon::now()->subSeconds(10),
            'last_action' => Carbon::now(),
            'finishedat' => 0,
        ]);

        $this->assertStringEndsWith('/s', $this->service->getPeerDownloadSpeed($peer));
    }

    public function test_get_peer_download_speed_for_seeder_uses_finish_time(): void
    {
        $peer = $this->makePeer([
            'downloaded' => 2000,
            'downloadoffset' => 0,
            'seeder' => true,
            'started' => Carbon::now()->subSeconds(20),
            'last_action' => Carbon::now(),
            'finishedat' => Carbon::now()->subSeconds(5),
        ]);

        $this->assertStringEndsWith('/s', $this->service->getPeerDownloadSpeed($peer));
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
}
