<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Http\Controllers\SnatchController;
use App\Http\Requests\SnatchRequest;
use App\Models\Snatch;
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
final class SnatchControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_index_returns_snatch_list(): void
    {
        $snatch = $this->makeSnatch(1, 10, 5);

        $collection = new Collection([$snatch]);

        /** @var TorrentStatsService&Mockery\MockInterface $repository */
        $repository = Mockery::mock(TorrentStatsService::class);
        $repository->shouldReceive('listSnatches')
            ->once()
            ->with(Mockery::type('int'))
            ->andReturn($collection);

        $controller = new SnatchController($repository);
        $request = SnatchRequest::create('/api/v1/x', 'GET', ['torrent_id' => 1]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $torrentId = $this->seedViewableTorrent($request);
        $request->merge(['torrent_id' => $torrentId]);
        $request->validateResolved();

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
        $this->assertArrayHasKey('data', $result);
    }

    public function test_index_returns_empty_list_when_no_snatches(): void
    {
        /** @var TorrentStatsService&Mockery\MockInterface $repository */
        $repository = Mockery::mock(TorrentStatsService::class);
        $repository->shouldReceive('listSnatches')
            ->once()
            ->with(Mockery::type('int'))
            ->andReturn(new Collection([]));

        $controller = new SnatchController($repository);
        $request = SnatchRequest::create('/api/v1/x', 'GET', ['torrent_id' => 1]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $torrentId = $this->seedViewableTorrent($request);
        $request->merge(['torrent_id' => $torrentId]);
        $request->validateResolved();

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
        $this->assertArrayHasKey('data', $result);
    }

    public function test_index_validates_torrent_id_required(): void
    {
        $this->expectException(ValidationException::class);

        /** @var TorrentStatsService&Mockery\MockInterface $repository */
        $repository = Mockery::mock(TorrentStatsService::class);
        $repository->shouldNotReceive('listSnatches');

        $controller = new SnatchController($repository);
        $request = SnatchRequest::create('/api/v1/snatches', 'GET', []);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $request->validateResolved();

        $controller->index($request);
    }

    /**
     * Create a Snatch model instance with all attributes needed by SnatchResource.
     */
    private function makeSnatch(int $id, int $torrentid, int $userid): Snatch
    {
        $snatch = new Snatch;
        $snatch->id = $id;
        $snatch->torrentid = $torrentid;
        $snatch->userid = $userid;
        $snatch->uploaded = 1073741824;
        $snatch->downloaded = 536870912;
        $snatch->to_go = 0;
        $snatch->seedtime = 3600;
        $snatch->leechtime = 1800;
        $snatch->last_action = now()->toDateTimeString();
        $snatch->startdat = now()->toDateTimeString();
        $snatch->completedat = null;
        $snatch->finished = 0;

        return $snatch;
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
