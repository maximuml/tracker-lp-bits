<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\MeiliSearchRepositoryInterface;
use App\Contracts\Repositories\TorrentAjaxRepositoryInterface;
use App\Enums\Permission\PermissionEnum;
use App\Models\Snatch;
use App\Models\Torrent;
use App\Models\User;
use App\Services\PermissionChecker;
use App\Support\Config\SiteConfig;
use App\Support\Database;
use App\Support\Html\SafeHtml;
use App\Support\Network;
use App\Support\Pagination;
use App\Support\RequestValues;
use App\Support\UserDisplay;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\CommunicationException;

final class TorrentAjaxRepository implements TorrentAjaxRepositoryInterface
{
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function toStr(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public function __construct(
        private readonly MeiliSearchRepositoryInterface $meiliSearchRepository,
        private readonly TorrentModerationRepository $torrentModerationRepository,
        private readonly PermissionChecker $permissionChecker,
    ) {}

    /**
     * @return Collection<int, \stdClass>
     */
    public function fileList(int $torrentId): Collection
    {
        return DB::table('files')
            ->where('torrent', $torrentId)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function snatchList(int $torrentId): array
    {
        $torrentName = Torrent::query()->where('id', $torrentId)->value('name') ?? '';
        $count = DB::table('snatched')
            ->where('finished', 1)
            ->where('torrentid', $torrentId)
            ->count();

        $perPage = 25;
        $scriptName = RequestValues::serverValue('SCRIPT_NAME');
        $href = $scriptName !== '' ? $scriptName.'?id='.$torrentId.'&' : '?id='.$torrentId.'&';
        $pager = Pagination::pager($perPage, $count, $href);

        $offset = (int) $pager[3];
        $rpp = (int) $pager[4];

        $snatchedRows = DB::table('snatched')
            ->where('finished', 1)
            ->where('torrentid', $torrentId)
            ->orderByDesc('completedat')
            ->offset($offset)
            ->limit($rpp)
            ->get();

        /** @var array<int, int> $snatchUserIds */
        $snatchUserIds = array_values($snatchedRows->pluck('userid')->filter()->unique()->map(fn (mixed $v): int => self::toInt($v))->all());
        if ($snatchUserIds !== []) {
            UserDisplay::preload($snatchUserIds);
        }

        return [
            'id' => $torrentId,
            'torrentName' => $torrentName,
            'count' => $count,
            'pagertop' => $pager[0],
            'pagerbottom' => $pager[1],
            'pager' => $pager[6],
            'snatchedRows' => $snatchedRows,
        ];
    }

    /**
     * @return list{string, list<string>, list<int>}
     */
    public function searchSuggest(string $searchstr): array
    {
        $result = [$searchstr, [], []];

        if ($searchstr === '') {
            return $result;
        }

        $cacheKey = 'searchsuggest_'.hash('sha256', $searchstr);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && count($cached) === 3) {
            return [
                isset($cached[0]) && is_scalar($cached[0]) ? (string) $cached[0] : $searchstr,
                array_values(array_map(fn (mixed $v): string => self::toStr($v), is_array($cached[1] ?? null) ? $cached[1] : [])),
                array_values(array_map(fn (mixed $v): int => self::toInt($v), is_array($cached[2] ?? null) ? $cached[2] : [])),
            ];
        }

        $rows = DB::table('suggest')
            ->selectRaw('keywords AS suggest, COUNT(*) AS count')
            ->where('keywords', 'like', addcslashes($searchstr, '%_\\').'%')
            ->groupBy('keywords')
            ->orderByDesc('count')
            ->orderByDesc('keywords')
            ->limit(10)
            ->get();

        foreach ($rows as $row) {
            $result[1][] = self::toStr($row->suggest ?? null);
            $result[2][] = self::toInt($row->count ?? null);
        }

        Cache::put($cacheKey, $result, now()->addMinutes(10));

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function autocompleteTorrents(string $query, ?User $user): array
    {
        if ($query === '' || $user === null) {
            return ['torrents' => []];
        }

        try {
            $torrents = $this->meiliSearchRepository->autocomplete($query, 10, $user);
        } catch (ApiException|CommunicationException) {
            $torrents = [];
        }

        return ['torrents' => $torrents];
    }

    /**
     * @return array<string, mixed>
     */
    public function peerList(int $torrentId, ?User $currentUser = null): array
    {
        $torrent = Torrent::query()->findOrFail($torrentId, ['id', 'owner', 'size', 'anonymous', 'seeders', 'leechers']);
        $torrentArr = $torrent->toArray();

        $startedField = Database::unixTimestampField('started');
        $lastActionField = Database::unixTimestampField('last_action');
        $peerRows = DB::table('peers')
            ->where('torrent', $torrentId)
            ->selectRaw("id, seeder, finishedat, downloadoffset, uploadoffset, ip, ipv4, ipv6, port, uploaded, downloaded, to_go, {$startedField} AS st, connectable, agent, peer_id, {$lastActionField} AS la, userid") // @phpstan-ignore argument.type
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        $seeders = [];
        $leechers = [];
        foreach ($peerRows as $subrow) {
            if (self::toInt($subrow['seeder'] ?? null) === 1) {
                $seeders[] = $subrow;
            } else {
                $leechers[] = $subrow;
            }
        }

        usort($seeders, fn ($a, $b) => $b['uploaded'] <=> $a['uploaded']);
        usort($leechers, fn ($a, $b) => $a['to_go'] <=> $b['to_go']);

        // Read paths never persist peer counters — announce (PeerLifecycle) and
        // cleanup (PeerCleanupTask resync) own torrents.seeders/leechers. The
        // live counts are still returned so the panel reflects actual peers
        // even when the denormalized columns drift between announcements.
        $seedersCount = count($seeders);
        $leechersCount = count($leechers);
        $torrentArr['seeders'] = $seedersCount;
        $torrentArr['leechers'] = $leechersCount;

        $allPeers = array_merge($seeders, $leechers);
        $userIds = array_unique(array_map(fn (mixed $v): int => self::toInt($v), array_filter(array_column($allPeers, 'userid'))));

        if ($userIds !== []) {
            UserDisplay::preload($userIds);
        }

        $privacyData = [];
        foreach ($userIds as $uid) {
            $row = UserDisplay::row($uid);
            $privacyData[$uid] = is_array($row) ? self::toStr($row['privacy'] ?? null) : '';
        }

        $peerIpInfo = [];
        $locationMap = [];
        foreach (array_merge($seeders, $leechers) as $peer) {
            $peerId = self::toInt($peer['id'] ?? null);
            $ips = array_filter(array_map(fn (mixed $v): string => self::toStr($v), [$peer['ipv4'] ?? '', $peer['ipv6'] ?? '']));
            $peerIpInfo[$peerId] = [];
            foreach ($ips as $ip) {
                if (! isset($locationMap[$ip])) {
                    $locationMap[$ip] = Network::ipLocationWithContext($ip);
                }
                [$locPub, $locMod] = $locationMap[$ip];
                $peerIpInfo[$peerId][] = [
                    'ip' => $ip,
                    'public' => $locPub,
                    'mod' => $locMod,
                ];
            }
        }

        $usernameHtmlMap = [];
        foreach ($userIds as $uid) {
            $usernameHtmlMap[$uid] = UserDisplay::username($uid, false, true, true, true);
        }

        $enablelocationTweak = SiteConfig::current()->tweak->enableLocation();
        $showLocationColumn = $enablelocationTweak || ($currentUser !== null && $this->permissionChecker->userCan(PermissionEnum::VIEW_USER_CONFIDENTIAL_INFO->value, false, $currentUser->id));

        return [
            'torrent' => $torrentArr,
            'seeders' => $seeders,
            'leechers' => $leechers,
            'privacyData' => $privacyData,
            'showLocationColumn' => $showLocationColumn,
            'peerIpInfo' => $peerIpInfo,
            'usernameHtmlMap' => $usernameHtmlMap,
            'enablelocationTweak' => $enablelocationTweak,
            'currentUser' => $currentUser,
            'CURUSER' => $currentUser !== null ? $currentUser->toArray() : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function userTorrentList(int $targetUserId, string $type, int $page, ?User $currentUser = null): array
    {
        if (! in_array($type, ['uploaded', 'seeding', 'leeching', 'completed', 'incomplete'], true)) {
            return [
                'id' => $targetUserId,
                'type' => $type,
                'rows' => [],
                'count' => 0,
                'total_size' => 0,
                'pagertop' => SafeHtml::fromPlainText(''),
                'pagerbottom' => SafeHtml::fromPlainText(''),
                'pager' => [],
                'torrentlist' => '',
                'seedTimeAndUploaded' => collect(),
            ];
        }

        $pageSize = 100;
        $href = "/web/getusertorrentlistajax?userid={$targetUserId}&type={$type}&";

        $query = $this->buildUserTorrentQuery($targetUserId, $type, $currentUser);
        $count = (int) (clone $query)->count();
        $totalSize = (int) (clone $query)->sum('torrents.size');

        $pager = Pagination::pager($pageSize, $count, $href);
        $offset = (int) $pager[3];
        $rpp = (int) $pager[4];

        $rows = $query->offset($offset)->limit($rpp)->get()->map(fn ($r) => (array) $r)->all();

        $seedTimeAndUploaded = collect();
        if ($type === 'uploaded' && ! empty($rows)) {
            $torrentIds = array_column($rows, 'torrent');
            $seedTimeAndUploaded = Snatch::query()
                ->where('userid', $targetUserId)
                ->whereIn('torrentid', $torrentIds)
                ->select(['seedtime', 'uploaded', 'torrentid'])
                ->get()
                ->keyBy('torrentid');
        }

        return [
            'id' => $targetUserId,
            'type' => $type,
            'rows' => $rows,
            'count' => $count,
            'total_size' => $totalSize,
            'pagertop' => $pager[0],
            'pagerbottom' => $pager[1],
            'pager' => $pager[6],
            'torrentRep' => $this->torrentModerationRepository,
            'seedTimeAndUploaded' => $seedTimeAndUploaded,
        ];
    }

    private function buildUserTorrentQuery(int $targetUserId, string $type, ?User $currentUser = null): Builder
    {
        switch ($type) {
            case 'uploaded':
                $query = DB::table('torrents')
                    ->leftJoin('categories', 'torrents.category', '=', 'categories.id')
                    ->where('torrents.owner', $targetUserId)
                    ->select([
                        'torrents.id as torrent', 'torrents.name as torrentname', 'torrents.seeders', 'torrents.leechers',
                        'torrents.anonymous', 'torrents.banned', 'torrents.approval_status', 'categories.name as catname',
                        'categories.image', 'torrents.category', 'torrents.sp_state', 'torrents.size', 'torrents.hr',
                        'torrents.added', 'torrents.owner as userid', 'categories.mode as search_box_id',
                    ])
                    ->orderByDesc('torrents.id');

                if ($currentUser === null || ($currentUser->id !== $targetUserId && ! $this->permissionChecker->userCan(PermissionEnum::VIEW_ANONYMOUS->value, false, $currentUser->id))) {
                    $query->where('torrents.anonymous', 0);
                }

                return $query;

            case 'seeding':
                return DB::table('peers')
                    ->leftJoin('torrents', 'peers.torrent', '=', 'torrents.id')
                    ->leftJoin('categories', 'torrents.category', '=', 'categories.id')
                    ->leftJoin('snatched', 'torrents.id', '=', 'snatched.torrentid')
                    ->where('peers.userid', $targetUserId)
                    ->where('snatched.userid', $targetUserId)
                    ->where('peers.seeder', 1)
                    ->select([
                        'peers.torrent', 'torrents.added', 'snatched.uploaded', 'snatched.downloaded', 'snatched.seedtime',
                        'torrents.name as torrentname', 'torrents.sp_state', 'torrents.banned', 'torrents.approval_status',
                        'categories.name as catname', 'torrents.size', 'torrents.hr', 'categories.image',
                        'torrents.category', 'torrents.seeders', 'torrents.leechers', 'snatched.userid',
                        'categories.mode as search_box_id', 'peers.peer_id', 'peers.agent', 'peers.port', 'peers.ipv4', 'peers.ipv6',
                    ])
                    ->orderByDesc('peers.id');

            case 'leeching':
                return DB::table('peers')
                    ->leftJoin('torrents', 'peers.torrent', '=', 'torrents.id')
                    ->leftJoin('categories', 'torrents.category', '=', 'categories.id')
                    ->leftJoin('snatched', 'torrents.id', '=', 'snatched.torrentid')
                    ->where('peers.userid', $targetUserId)
                    ->where('snatched.userid', $targetUserId)
                    ->where('peers.seeder', 0)
                    ->select([
                        'peers.torrent', 'torrents.added', 'snatched.uploaded', 'snatched.downloaded', 'snatched.seedtime',
                        'torrents.name as torrentname', 'torrents.sp_state', 'torrents.banned', 'torrents.approval_status',
                        'categories.name as catname', 'torrents.size', 'torrents.hr', 'categories.image',
                        'torrents.category', 'torrents.seeders', 'torrents.leechers', 'snatched.userid',
                        'categories.mode as search_box_id', 'peers.peer_id', 'peers.agent', 'peers.port', 'peers.ipv4', 'peers.ipv6',
                    ])
                    ->orderByDesc('peers.id');

            case 'completed':
                return DB::table('torrents')
                    ->leftJoin('snatched', 'torrents.id', '=', 'snatched.torrentid')
                    ->leftJoin('categories', 'torrents.category', '=', 'categories.id')
                    ->where('snatched.finished', 1)
                    ->where('snatched.userid', $targetUserId)
                    ->where('torrents.owner', '!=', $targetUserId)
                    ->select([
                        'torrents.id as torrent', 'torrents.name as torrentname', 'categories.name as catname',
                        'torrents.banned', 'torrents.approval_status', 'categories.image', 'torrents.category',
                        'torrents.sp_state', 'torrents.size', 'torrents.hr', 'torrents.added', 'snatched.uploaded',
                        'snatched.seedtime', 'snatched.leechtime', 'snatched.completedat', 'snatched.userid',
                        'categories.mode as search_box_id',
                    ])
                    ->orderByDesc('snatched.id');

            case 'incomplete':
                return DB::table('torrents')
                    ->leftJoin('snatched', 'torrents.id', '=', 'snatched.torrentid')
                    ->leftJoin('categories', 'torrents.category', '=', 'categories.id')
                    ->where('snatched.finished', 0)
                    ->where('snatched.userid', $targetUserId)
                    ->where('torrents.owner', '!=', $targetUserId)
                    ->select([
                        'torrents.id as torrent', 'torrents.name as torrentname', 'torrents.banned',
                        'torrents.approval_status', 'categories.name as catname', 'categories.image',
                        'torrents.category', 'torrents.sp_state', 'torrents.size', 'torrents.hr', 'torrents.added',
                        'snatched.uploaded', 'snatched.downloaded', 'snatched.leechtime', 'snatched.seedtime',
                        'snatched.userid', 'categories.mode as search_box_id',
                    ])
                    ->orderByDesc('snatched.id');
        }

        throw new \InvalidArgumentException("Unknown user torrent list type: {$type}");
    }

    /**
     * Finished snatchers of a torrent joined with users — reseed notify targets.
     *
     * @return list<array<string, mixed>>
     */
    public function listFinishedSnatchersForReseed(int $torrentId): array
    {
        /** @var list<array<string, mixed>> */
        return array_values(DB::table('snatched')
            ->join('users', 'snatched.userid', '=', 'users.id')
            ->join('torrents', 'snatched.torrentid', '=', 'torrents.id')
            ->where('snatched.finished', 1)
            ->where('snatched.torrentid', $torrentId)
            ->get(['snatched.userid', 'snatched.torrentid', 'torrents.name as torrent_name', 'users.id'])
            ->map(fn ($r): array => (array) $r)
            ->all());
    }

    /**
     * Latest snatched row for a user on a torrent.
     *
     * @return array<string, mixed>|null
     */
    public function getLatestSnatchForUser(int $torrentId, int $userId): ?array
    {
        $row = DB::table('snatched')
            ->where('torrentid', $torrentId)
            ->where('userid', $userId)
            ->orderBy('id', 'desc')
            ->first();

        if ($row === null) {
            return null;
        }

        /** @var array<string, mixed> */
        return (array) $row;
    }
}
