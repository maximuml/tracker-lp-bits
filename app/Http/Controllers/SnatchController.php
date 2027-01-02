<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SnatchRequest;
use App\Http\Resources\SnatchResource;
use App\Models\Torrent;
use App\Services\TorrentStatsService;
use App\Support\Cast;
use Illuminate\Support\Facades\Gate;

class SnatchController extends Controller
{
    private TorrentStatsService $statsService;

    /**
     * @return mixed
     */
    public function __construct(TorrentStatsService $statsService)
    {
        $this->statsService = $statsService;
    }

    /**
     * @return array<string, mixed>
     */
    public function index(SnatchRequest $request): array
    {
        // Audit5 N13: same view policy as the details page.
        $torrent = Torrent::findOrFail(Cast::toInt($request->torrent_id));
        Gate::forUser($request->user())->authorize('view', $torrent);
        $snatches = $this->statsService->listSnatches($request->torrent_id);
        $resource = SnatchResource::collection($snatches);

        return $this->success($resource);
    }
}
