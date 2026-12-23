<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Http\Controllers\PeerController;
use App\Http\Requests\PeerRequest;
use App\Models\Peer;
use App\Models\Torrent;
use App\Models\User;
use App\Services\TorrentStatsService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class PeerControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_index_returns_seeder_and_leecher_lists(): void
    {
        $seeder = $this->makePeer(1, 10, 1);

        $seederList = new Collection([$seeder]);
        $leecherList = new Collection([]);

        /** @var TorrentStatsService&Mockery\MockInterface $repository */
        $repository = Mockery::mock(TorrentStatsService::class);
        $repository->shouldReceive('listPeers')
            ->once()
            ->with(Mockery::type('int'))
            ->andReturn([
                'seeder_list' => $seederList,
                'leecher_list' => $leecherList,
            ]);

        $controller = new PeerController($repository);
        $request = PeerRequest::create('/api/v1/x', 'GET', ['torrent_id' => 1]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $torrentId = $this->seedViewableTorrent($request);
        $request->merge(['torrent_id' => $torrentId]);
        $request->validateResolved();

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('seeder_list', $result['data']);
        $this->assertArrayHasKey('leecher_list', $result['data']);
    }

    public function test_index_returns_empty_lists_when_no_peers(): void
    {
        /** @var TorrentStatsService&Mockery\MockInterface $repository */
        $repository = Mockery::mock(TorrentStatsService::class);
        $repository->shouldReceive('listPeers')
            ->once()
            ->with(Mockery::type('int'))
            ->andReturn([
                'seeder_list' => new Collection([]),
                'leecher_list' => new Collection([]),
            ]);

        $controller = new PeerController($repository);
        $request = PeerRequest::create('/api/v1/x', 'GET', ['torrent_id' => 1]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $torrentId = $this->seedViewableTorrent($request);
        $request->merge(['torrent_id' => $torrentId]);
        $request->validateResolved();

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
        $this->assertSame([], $result['data']['seeder_list']);
        $this->assertSame([], $result['data']['leecher_list']);
    }

    public function test_index_validates_torrent_id_required(): void
    {
        $this->expectException(ValidationException::class);

        /** @var TorrentStatsService&Mockery\MockInterface $repository */
        $repository = Mockery::mock(TorrentStatsService::class);
        $repository->shouldNotReceive('listPeers');

        $controller = new PeerController($repository);
        $request = PeerRequest::create('/api/v1/peers', 'GET', []);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $request->validateResolved();

        $controller->index($request);
    }

    /**
     * Create a Peer model instance with all attributes needed by PeerResource.
     */
    private function makePeer(int $id, int $torrent, int $seeder): Peer
    {
        $peer = new Peer;
        $peer->id = $id;
        $peer->torrent = $torrent;
        $peer->seeder = $seeder;
        $peer->connectable = 1;
        $peer->uploaded = 1073741824;
        $peer->downloaded = 536870912;
        $peer->to_go = 0;
        $peer->peer_id = 'peer123';
        $peer->agent = 'uTorrent';
        $peer->last_action = now()->toDateTimeString();
        $peer->started = now()->toDateTimeString();

        return $peer;
    }

    /**
     * Audit5 N13: index() now authorizes the view policy against a real
     * torrent row — seed one and authenticate the request.
     *
     * @return int
     */
    private function seedViewableTorrent(Request $request): int
    {
        $owner = User::factory()->create();
        $torrent = Torrent::factory()->create(['owner' => (int) $owner->getKey()]);
        $viewer = User::factory()->create();
        $request->setUserResolver(static fn () => $viewer);

        return (int) (int) $torrent->getKey();
    }
}
