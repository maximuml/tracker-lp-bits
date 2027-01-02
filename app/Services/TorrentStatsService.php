<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\TorrentAjaxRepositoryInterface;
use App\Enums\PeerSeeder;
use App\Models\Peer;
use App\Models\Snatch;
use App\Models\Torrent;
use App\Models\TorrentTag;
use App\Repositories\BookmarkRepository;
use App\Repositories\PeerRepository;
use App\Repositories\SnatchRepository;
use App\Repositories\TorrentDetailRepository;
use App\Support\Format;
use App\Support\Strings;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Torrent statistics and aggregate query helpers.
 *
 * Extracted from TorrentRepository to reduce god-object surface area.
 * Covers peer/snatch listing, speed/ratio calculations, and aggregate
 * lookups (comments, tags, bookmarks, snatch info, user-value fetch).
 */
class TorrentStatsService
{
    public function __construct(
        private readonly TorrentAjaxRepositoryInterface $torrentAjaxRepository,
        private readonly TorrentDetailRepository $torrentDetailRepository,
        private readonly PeerRepository $peerRepository,
        private readonly SnatchRepository $snatchRepository,
        private readonly BookmarkRepository $bookmarkRepository,
    ) {}

    /**
     * @param  mixed  $torrentId
     * @return array{seeder_list: Collection<int, mixed>, leecher_list: Collection<int, mixed>}
     */
    public function listPeers($torrentId)
    {
        $seederList = $leecherList = collect();
        $peers = $this->peerRepository->listForTorrent(is_int($torrentId) || is_string($torrentId) ? $torrentId : 0)
            ->groupBy('seeder');
        $seederGroup = $peers->get(PeerSeeder::YES->value);
        if ($seederGroup instanceof Collection) {
            $seederList = $seederGroup->sort(function ($a, $b) {
                $x = $a->uploaded;
                $y = $b->uploaded;
                if ($x == $y) {
                    return 0;
                }
                if ($x < $y) {
                    return 1;
                }

                return -1;
            });
            $seederList = $this->formatPeers($seederList);
        }
        $leecherGroup = $peers->get(PeerSeeder::NO->value);
        if ($leecherGroup instanceof Collection) {
            $leecherList = $leecherGroup->sort(function ($a, $b) {
                $x = $a->to_go;
                $y = $b->to_go;
                if ($x == $y) {
                    return 0;
                }
                if ($x < $y) {
                    return -1;
                }

                return 1;
            });
            $leecherList = $this->formatPeers($leecherList);
        }

        return [
            'seeder_list' => $seederList,
            'leecher_list' => $leecherList,
        ];

    }

    public function getPeerUploadSpeed(Peer $peer): string
    {
        $diff = $peer->uploaded - $peer->uploadoffset;
        $started = $peer->started;
        $lastAction = $peer->last_action;
        $seconds = $started instanceof Carbon && $lastAction instanceof Carbon ? max(1, $started->diffInSeconds($lastAction, true)) : 1;

        return Format::size($diff / $seconds).'/s';
    }

    public function getPeerDownloadSpeed(Peer $peer): string
    {
        $diff = $peer->downloaded - $peer->downloadoffset;
        $started = $peer->started;
        $lastAction = $peer->last_action;
        $finishedAt = $peer->finishedat;
        if ($peer->isSeeder()) {
            $seconds = $started instanceof Carbon ? max(1, $started->diffInSeconds($finishedAt, true)) : 1;
        } else {
            $seconds = $started instanceof Carbon && $lastAction instanceof Carbon ? max(1, $started->diffInSeconds($lastAction, true)) : 1;
        }

        return Format::size($diff / $seconds).'/s';
    }

    public function getDownloadProgress(Peer $peer): string
    {
        $size = max(1, (int) ($peer->relative_torrent->size ?? 0));

        return sprintf('%.2f%%', 100 * (1 - ($peer->to_go / $size)));
    }

    /**
     * @return float|string
     */
    public function getShareRatio(Peer $peer)
    {
        if ($peer->downloaded) {
            $ratio = floor(($peer->uploaded / $peer->downloaded) * 1000) / 1000;
        } elseif ($peer->uploaded) {
            $ratio = 'Infinity';
        } else {
            $ratio = '---';
        }

        return $ratio;
    }

    /**
     * @param  Collection<int, Peer>  $peers
     * @return Collection<int, Peer>
     */
    private function formatPeers(Collection $peers)
    {
        foreach ($peers as &$item) {
            $started = $item->started;
            $lastAction = $item->last_action;
            $item->setAttribute('upload_text', sprintf('%s@%s', Format::size($item->uploaded), $this->getPeerUploadSpeed($item)));
            $item->setAttribute('download_text', sprintf('%s@%s', Format::size($item->downloaded), $this->getPeerDownloadSpeed($item)));
            $item->setAttribute('download_progress', $this->getDownloadProgress($item));
            $item->setAttribute('share_ratio', $this->getShareRatio($item));
            $item->setAttribute('connect_time_total', $started instanceof Carbon ? $started->diffForHumans() : '');
            $item->setAttribute('last_action_human', $lastAction instanceof Carbon ? $lastAction->diffForHumans() : '');
            $item->setAttribute('agent_human', htmlspecialchars(Strings::userAgentClient($item->agent)));
        }

        return $peers;
    }

    /**
     * @param  mixed  $torrentId
     * @return mixed
     */
    public function listSnatches($torrentId)
    {
        $snatches = $this->snatchRepository->paginateFinishedForTorrent(is_numeric($torrentId) ? (int) $torrentId : 0);

        return $snatches;
    }

    /**
     * Latest comment per torrent, keyed by torrent id.
     *
     * @param  array<int, int>  $torrentIds
     * @return array<int, array{user: int|string, added: string, text: string, ...}>
     */
    public function getLastComments(array $torrentIds): array
    {
        $torrentIds = array_values(array_unique(array_filter(array_map('intval', $torrentIds))));
        if ($torrentIds === []) {
            return [];
        }

        $rows = $this->torrentDetailRepository->listLastCommentsForTorrents($torrentIds);

        $map = [];
        foreach ($rows as $lastcom) {
            /** @var array<string, mixed> $row */
            $row = (array) $lastcom;
            $key = is_numeric($lastcom->torrent ?? null) ? (int) $lastcom->torrent : 0;
            /** @var array{user: int|string, added: string, text: string, ...} $merged */
            $merged = array_merge($row, array_values($row));
            $map[$key] = $merged;
        }

        return $map;
    }

    /**
     * Get torrent tag records keyed by torrent id.
     *
     * @param  array<int, int>  $torrentIds
     * @return Collection<int|string, \Illuminate\Database\Eloquent\Collection<int, TorrentTag>>
     */
    public function getTorrentTagsGrouped(array $torrentIds)
    {
        return $this->torrentDetailRepository->listTagsGroupedByTorrent($torrentIds);
    }

    /**
     * Return the bookmarked torrent ids for a user.
     *
     * Mirrors the legacy {@see TorrentBookmark::bookmarkArray()}.
     *
     * @return array<int, int>
     */
    public function getBookmarkTorrentIds(int $userId): array
    {
        $rows = $this->bookmarkRepository->pluckTorrentIdsForUser((int) $userId);

        if (empty($rows)) {
            return [0];
        }

        return array_map(fn ($id) => (int) $id, $rows);
    }

    /**
     * @return array<string, mixed>|false
     */
    public function getSnatchInfo(int|string $torrentId, int|string $userId): array|false
    {
        $record = $this->torrentAjaxRepository->getLatestSnatchForUser((int) $torrentId, (int) $userId);

        return $record ? (array) $record : false;
    }
}
