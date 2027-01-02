<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\FileResource;
use App\Models\File;
use App\Models\Torrent;
use App\Repositories\TorrentDetailRepository;
use App\Support\Cast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class FileController extends Controller
{
    public function __construct(private readonly TorrentDetailRepository $torrentDetailRepository) {}

    /**
     * torrent file list
     *
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        // Audit5 N13/N16: validate + cast the id, same view policy as the details page.
        $torrentId = Cast::toInt($request->torrent_id);
        $torrent = Torrent::findOrFail($torrentId);
        Gate::forUser($request->user())->authorize('view', $torrent);
        $files = $this->torrentDetailRepository->listFilesForTorrent($torrentId);
        $resource = FileResource::collection($files);

        return $this->success($resource);
    }
}
