<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\Permission;
use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\Enums\BookmarkFilter;
use App\Enums\Permission\PermissionEnum;
use App\Enums\TorrentApprovalStatus;
use App\Enums\TorrentVisible;
use App\Exceptions\NexusException;
use App\Http\Resources\TorrentResource;
use App\Models\AudioCodec;
use App\Models\Category;
use App\Models\Codec;
use App\Models\Media;
use App\Models\Processing;
use App\Models\SearchBox;
use App\Models\Source;
use App\Models\Standard;
use App\Models\Torrent;
use App\Models\User;
use App\Support\Config\SiteConfig;
use App\Support\Description;
use App\Support\Locale;
use App\Support\Logger;
use App\Support\Torrent\TorrentStatus;
use App\Utils\ApiQueryBuilder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Torrent repository: listing, detail, peer/snatch, and presentation helpers.
 *
 * Purchase, download, and moderation logic has been extracted to:
 *
 * @see TorrentPurchaseRepository
 * @see TorrentDownloadRepository
 * @see TorrentModerationRepository
 */
class TorrentRepository extends BaseRepository implements TorrentRepositoryInterface
{
    public function __construct(
        private readonly TorrentDownloadRepositoryInterface $downloadRepository,
        private readonly TorrentStatus $torrentStatus,
    ) {}

    /** @var array<int, string> */
    private static array $defaultLoadRelationships = [
        'basic_category', 'basic_category.search_box',
        'basic_audiocodec', 'basic_codec', 'basic_medium',
        'basic_source', 'basic_processing', 'basic_standard', ];

    /** @var array<int, string> */
    private static array $allowIncludes = ['user', 'extra', 'tags'];

    /** @var array<int, string> */
    private static array $allowIncludeCounts = ['thank_users', 'reward_logs'];

    /** @var array<int, string> */
    private static array $allowIncludeFields = [
        'has_bookmarked', 'has_thanked', 'has_rewarded',
        'description', 'download_url', 'active_status',
    ];

    /** @var array<int, string> */
    private static array $allowFilters = [
        'title', 'category', 'source', 'medium', 'codec', 'audiocodec', 'standard', 'processing',
        'owner', 'visible', 'added', 'size', 'sp_state', 'leechers', 'seeders', 'times_completed',
        'bookmark',
    ];

    /** @var array<int, string> */
    private static array $allowSorts = ['id', 'comments', 'size', 'seeders', 'leechers', 'times_completed'];

    /**
     * fetch torrent list
     *
     * @return mixed
     */
    public function getList(Request $request, User $user, ?string $sectionName = null)
    {
        if (empty($sectionName)) {
            $sectionId = (int) SearchBox::getBrowseMode();
            $searchBox = SearchBox::query()->find($sectionId);
        } else {
            $searchBox = SearchBox::query()->where('name', $sectionName)->first();
        }
        if (! $searchBox instanceof SearchBox) {
            throw new NexusException(Locale::trans('upload.invalid_section', [], null));
        }
        $categoryIdList = $searchBox->categories()->pluck('id')->all();
        // query this info default
        $query = Torrent::query()->with(self::$defaultLoadRelationships)
            ->whereIn('category', $categoryIdList)
            ->orderBy('pos_state', 'desc');
        $apiQueryBuilder = ApiQueryBuilder::for(TorrentResource::NAME, $query, $request)
            ->allowIncludes(self::$allowIncludes)
            ->allowIncludeCounts(self::$allowIncludeCounts)
            ->allowIncludeFields(self::$allowIncludeFields)
            ->allowFilters(self::$allowFilters)
            ->allowSorts(self::$allowSorts)
            ->registerCustomFilter('title', function (Builder $query, Request $request) {
                $titleRaw = $request->input(ApiQueryBuilder::PARAM_NAME_FILTER.'.title');
                $title = trim(str_replace('.', ' ', is_scalar($titleRaw) ? (string) $titleRaw : ''));
                if ($title) {
                    $titleParts = explode(' ', $title);
                    $keywordCount = 1;
                    foreach ($titleParts as $titlePart) {
                        if ($keywordCount > 3) {
                            break;
                        }
                        $titlePart = trim($titlePart);
                        $query->where(function (Builder $query) use ($titlePart) {
                            $query->where('name', 'like', '%'.$titlePart.'%');
                        });
                        $keywordCount++;
                    }
                }
            })
            ->registerCustomFilter('bookmark', function (Builder $query, Request $request) use ($user) {
                $filterBookmark = $request->input(ApiQueryBuilder::PARAM_NAME_FILTER.'.bookmark');
                if ($filterBookmark === BookmarkFilter::INCLUDE->value) {
                    $query->whereHas('bookmarks', function (Builder $query) use ($user) {
                        $query->where('userid', $user->id);
                    });
                } elseif ($filterBookmark === BookmarkFilter::EXCLUDE->value) {
                    $query->whereDoesntHave('bookmarks', function (Builder $query) use ($user) {
                        $query->where('userid', $user->id);
                    });
                }
            })
            ->registerCustomFilter('visible', function (Builder $query, Request $request) {
                $filterVisible = $request->input(ApiQueryBuilder::PARAM_NAME_FILTER.'.visible', Torrent::FILTER_VISIBLE_YES);
                if ($filterVisible === Torrent::FILTER_VISIBLE_YES) {
                    $query->where('visible', TorrentVisible::YES->value);
                } elseif ($filterVisible === Torrent::FILTER_VISIBLE_NO) {
                    $query->where('visible', TorrentVisible::NO->value);
                }
            });
        /** @var Builder<Torrent> $query */
        $query = $apiQueryBuilder->build();
        $this->applyViewerScope($query, $request, $user);
        if (! $apiQueryBuilder->hasSort() || ! $apiQueryBuilder->hasSort('id')) {
            $query->orderBy('id', 'desc');
        }
        Logger::writeWithContext((string) 'before query torrent list', (string) 'info', (bool) false);
        /** @var LengthAwarePaginator<int, Torrent> $torrents */
        $torrents = $query->paginate($this->getPerPageFromRequest($request));
        Logger::writeWithContext((string) 'after query torrent list', (string) 'info', (bool) false);

        return $this->appendIncludeFields($apiQueryBuilder, $user, $torrents);
    }

    /**
     * @return mixed
     */
    public function getDetail(int $id, User $user)
    {
        // query this info default
        $query = Torrent::query()->with(self::$defaultLoadRelationships);
        $apiQueryBuilder = ApiQueryBuilder::for(TorrentResource::NAME, $query)
            ->allowIncludes(self::$allowIncludes)
            ->allowIncludeCounts(self::$allowIncludeCounts)
            ->allowIncludeFields(self::$allowIncludeFields);
        Logger::writeWithContext((string) 'before query torrent detail', (string) 'info', (bool) false);
        $torrent = $apiQueryBuilder->build()->findOrFail($id);
        Gate::forUser($user)->authorize('view', $torrent);
        Logger::writeWithContext((string) 'after query torrent detail', (string) 'info', (bool) false);
        /** @var array<int, Torrent> $torrents */
        $torrents = [$torrent];
        $torrentList = $this->appendIncludeFields($apiQueryBuilder, $user, $torrents);
        if (! is_array($torrentList)) {
            throw new NexusException('appendIncludeFields returned no array for a single torrent');
        }

        return $torrentList[0];
    }

    /**
     * Row-level visibility rules the API list used to skip entirely:
     * anonymous uploads, banned torrents, and unapproved torrents are
     * hidden from viewers without the matching rights — and
     * filter[owner]=X must not enumerate someone's anonymous releases.
     *
     * @param  Builder<Torrent>  $query
     */
    private function applyViewerScope(Builder $query, Request $request, User $user): void
    {
        if (! SiteConfig::current()->torrent->approvalStatusNoneVisible()
            && ! Permission::can(PermissionEnum::STAFF_MEMBER, $user)) {
            $query->where('approval_status', TorrentApprovalStatus::ALLOW->value);
        }

        if (! Permission::canViewBannedTorrent($user)) {
            $query->where(static function (Builder $q) use ($user) {
                $q->where('banned', 0)->orWhere('owner', $user->id);
            });
        }

        if (! Permission::canViewAnonymous($user)) {
            $ownerFiltered = $request->input(ApiQueryBuilder::PARAM_NAME_FILTER.'.owner') !== null
                || $request->input(ApiQueryBuilder::PARAM_NAME_FILTER_ANY.'.owner') !== null;
            if ($ownerFiltered) {
                $query->where(static function (Builder $q) use ($user) {
                    $q->where('anonymous', 0)->orWhere('owner', $user->id);
                });
            }
        }
    }

    /**
     * @param  ApiQueryBuilder<Torrent>  $apiQueryBuilder
     * @param  iterable<int, Torrent>  $torrentList
     * @return mixed
     */
    private function appendIncludeFields(ApiQueryBuilder $apiQueryBuilder, User $user, $torrentList)
    {
        $torrentIdArr = $bookmarkData = $thankData = $rewardData = $activeData = [];
        foreach ($torrentList as $torrent) {
            $torrentIdArr[] = (int) $torrent->id;
        }
        unset($torrent);
        if ($hasFieldHasBookmarked = $apiQueryBuilder->hasIncludeField('has_bookmarked')) {
            $bookmarkData = $user->bookmarks()->whereIn('torrentid', $torrentIdArr)->get()->keyBy('torrentid');
        }
        if ($hasFieldHasThanked = $apiQueryBuilder->hasIncludeField('has_thanked')) {
            $thankData = $user->thank_torrent_logs()->whereIn('torrentid', $torrentIdArr)->get()->keyBy('torrentid');
        }
        if ($hasFieldHasRewarded = $apiQueryBuilder->hasIncludeField('has_rewarded')) {
            $rewardData = $user->reward_torrent_logs()->whereIn('torrentid', $torrentIdArr)->get()->keyBy('torrentid');
        }
        if ($hasFieldActiveStatus = $apiQueryBuilder->hasIncludeField('active_status')) {
            $activeData = $this->torrentStatus->listLeechingSeedingStatus($user->id, $torrentIdArr);
        }
        Logger::writeWithContext((string) 'after prepare has data', (string) 'info', (bool) false);

        $downloadRepo = $this->downloadRepository;
        foreach ($torrentList as $torrent) {
            $id = $torrent->id;
            if ($hasFieldHasBookmarked) {
                $torrent->setAttribute('has_bookmarked', $bookmarkData->has($id));
            }
            if ($hasFieldHasThanked) {
                $torrent->setAttribute('has_thanked', $thankData->has($id));
            }
            if ($hasFieldHasRewarded) {
                $torrent->setAttribute('has_rewarded', $rewardData->has($id));
            }
            if ($hasFieldActiveStatus) {
                $torrent->setAttribute('active_status', $activeData[$id] ?? null);
            }

            if ($apiQueryBuilder->hasIncludeField('description') && $apiQueryBuilder->hasInclude('extra')) {
                $descriptionArr = Description::parse($torrent->extra->descr ?? '');
                $torrent->setAttribute('description', $descriptionArr);
                $torrent->setAttribute('images', Description::imageFromDescription($descriptionArr));
            }
            if ($apiQueryBuilder->hasIncludeField('download_url')) {
                $torrent->setAttribute('download_url', $downloadRepo->getDownloadUrl($id, $user));
            }
        }
        Logger::writeWithContext((string) 'after fill has data', (string) 'info', (bool) false);

        return $torrentList;
    }

    /**
     * @return mixed
     */
    public function getSearchBox(?int $id = null)
    {
        if ($id === null) {
            $id = SiteConfig::current()->main->browseCat();
        }
        $searchBox = SearchBox::query()->findOrFail((int) $id);
        $category = $searchBox->categories()->orderBy('sort_index')->orderBy('id')->get();
        $modalRows = [];
        $modalRows[] = $categoryFormatted = $this->formatRow(Category::getLabelName(), $category, 'category');
        if ($searchBox->showsubcat) {
            if ($searchBox->showsource) {
                $source = Source::query()->orderBy('sort_index')->orderBy('id')->get();
                $modalRows[] = $this->formatRow(Source::getLabelName(), $source, 'source');
            }
            if ($searchBox->showmedium) {
                $media = Media::query()->orderBy('sort_index')->orderBy('id')->get();
                $modalRows[] = $this->formatRow(Media::getLabelName(), $media, 'medium');
            }
            if ($searchBox->showcodec) {
                $codec = Codec::query()->orderBy('sort_index')->orderBy('id')->get();
                $modalRows[] = $this->formatRow(Codec::getLabelName(), $codec, 'codec');
            }
            if ($searchBox->showstandard) {
                $standard = Standard::query()->orderBy('sort_index')->orderBy('id')->get();
                $modalRows[] = $this->formatRow(Standard::getLabelName(), $standard, 'standard');
            }
            if ($searchBox->showprocessing) {
                $processing = Processing::query()->orderBy('sort_index')->orderBy('id')->get();
                $modalRows[] = $this->formatRow(Processing::getLabelName(), $processing, 'processing');
            }
            if ($searchBox->showaudiocodec) {
                $audioCodec = AudioCodec::query()->orderBy('sort_index')->orderBy('id')->get();
                $modalRows[] = $this->formatRow(AudioCodec::getLabelName(), $audioCodec, 'audio_codec');
            }
        }
        $results = [];
        $results['categories'] = $categoryFormatted['rows'];
        $results['modal_rows'] = $modalRows;

        return $results;
    }

    /**
     * @param  iterable<int, Category|Source|Media|Codec|Standard|Processing|AudioCodec>  $items
     * @return array{header: string, rows: list<array{label: string, value: int, name: string, active: int}>}
     */
    private function formatRow(string $header, iterable $items, string $name)
    {
        $result = [
            'header' => $header,
            'rows' => [[
                'label' => 'All',
                'value' => 0,
                'name' => $name,
                'active' => 1,
            ]],
        ];
        foreach ($items as $value) {
            $item = [
                'label' => $value->name,
                'value' => $value->id,
                'name' => $name,
                'active' => 0,
            ];
            $result['rows'][] = $item;
        }

        return $result;
    }

    /**
     * @param  list<string>  $columns
     */
    public function findById(int $id, array $columns = ['*']): ?Torrent
    {
        return Torrent::query()->where('id', $id)->first($columns);
    }

    /**
     * @param  list<string>  $columns
     */
    public function findOrFailById(int $id, array $columns = ['*']): Torrent
    {
        return Torrent::query()->findOrFail($id, $columns);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function updateFields(int $id, array $fields): void
    {
        Torrent::query()->where('id', $id)->update($fields);
    }

    /**
     * @param  list<int|string>  $posStates
     * @return Collection<int, int>
     */
    public function pluckIdsByPosStates(array $posStates): Collection
    {
        return Torrent::query()->whereIn('pos_state', $posStates)->pluck('id')
            ->map(fn ($id): int => is_numeric($id) ? (int) $id : 0)->values();
    }

    /**
     * Prepared torrents+categories+extras join for the RSS feed — the
     * controller layers dynamic filters (bookmarks, approval, paid, taxonomy).
     */
    public function newRssBaseQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('torrents')
            ->leftJoin('categories', 'torrents.category', '=', 'categories.id')
            ->leftJoin('torrent_extras', 'torrents.id', '=', 'torrent_extras.torrent_id')
            ->select('torrents.id', 'torrents.category', 'torrents.name', 'torrent_extras.descr', 'torrents.info_hash', 'torrents.size', 'torrents.added', 'torrents.anonymous', 'torrents.owner', 'categories.name as category_name');
    }

    public function getNameById(int $id): ?string
    {
        $name = Torrent::query()->where('id', $id)->value('name');

        return is_scalar($name) ? (string) $name : null;
    }

    public function getOwnerId(int $id): ?int
    {
        $owner = Torrent::query()->where('id', $id)->value('owner');

        return is_numeric($owner) ? (int) $owner : null;
    }

    /**
     * Per-uploader torrent aggregation for the bonus-history report.
     *
     * @return Collection<int, \stdClass>
     */
    public function listUploaderStats(string $startTime, string $endTime, int $minClass, string|Expression $sortColumn, string $sortDirection): Collection
    {
        return DB::table('torrents')
            ->leftJoin('users', 'torrents.owner', '=', 'users.id')
            ->where('users.class', '>=', $minClass)
            ->where('torrents.added', '>', $startTime)
            ->where('torrents.added', '<', $endTime)
            ->groupBy('users.id', 'users.username')
            ->orderBy($sortColumn, $sortDirection === 'desc' ? 'desc' : 'asc')
            ->get([
                'users.id AS userid',
                'users.username AS username',
                DB::raw('COUNT(torrents.id) AS torrent_count'),
                DB::raw('SUM(torrents.size) AS torrent_size'),
            ]);
    }

    /**
     * Latest torrent per owner, keyed by owner id.
     *
     * @param  array<int>  $ownerIds
     * @return Collection<int|string, \stdClass>
     */
    public function listLastTorrentsForOwners(array $ownerIds): Collection
    {
        return DB::table('torrents')
            ->whereIn('id', function (\Illuminate\Database\Query\Builder $q) use ($ownerIds) {
                $q->selectRaw('MAX(id)')->from('torrents')->whereIn('owner', $ownerIds)->groupBy('owner');
            })
            ->get(['id', 'name', 'added', 'owner'])
            ->keyBy('owner');
    }

    public function existsById(int $id): bool
    {
        return Torrent::query()->where('id', $id)->exists();
    }

    /**
     * Per-peer seeding/leeching rows for bonus calculation.
     *
     * @param  array<int|string, mixed>  $userIds
     * @return Collection<int, \stdClass>
     */
    public function listSeedingLeechingForUsers(array $userIds, int|float $minSize): Collection
    {
        return DB::table('torrents')
            ->leftJoin('peers', 'peers.torrent', '=', 'torrents.id')
            ->select('peers.userid', 'peers.seeder', 'torrents.size')
            ->whereIn('peers.userid', $userIds)
            ->where('torrents.size', '>', $minSize)
            ->groupBy('peers.torrent', 'peers.peer_id', 'peers.userid', 'peers.seeder')
            ->get();
    }

    /**
     * Duplicate-upload guard: the torrent id carrying this info hash.
     */
    public function findIdByInfoHash(string $infoHash): ?int
    {
        /** @var int|string|null */
        $id = Torrent::query()->where('info_hash', $infoHash)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Denied uploads for an owner — upload-gate quota check.
     */
    public function countDeniedByOwner(int $ownerId): int
    {
        return Torrent::query()
            ->where('owner', $ownerId)
            ->where('approval_status', TorrentApprovalStatus::DENY->value)
            ->count();
    }

    /**
     * Bulk seeders/leechers/comments counter refresh used by
     * UpdateTorrentSeedersEtc — upsert keyed on id.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function upsertCounters(array $rows): int
    {
        // upsert can INSERT a phantom torrent row when a queued peer row
        // references a since-deleted torrent id — restrict to existing ids.
        $rows = array_values(array_filter($rows, fn ($row) => is_numeric($row['id'] ?? null)));
        $ids = array_map(fn ($id): int => (int) $id, array_column($rows, 'id'));
        $existingIds = Torrent::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => is_numeric($id) ? (int) $id : 0)->all();
        $rows = array_values(array_filter($rows, fn ($row) => in_array((int) $row['id'], $existingIds, true)));
        if ($rows === []) {
            return 0;
        }

        return Torrent::query()->upsert($rows, ['id'], ['seeders', 'leechers', 'comments']);
    }

    /**
     * Absolute resync of denormalized peer counters (cleanup maintenance).
     * Per-row UPDATE only — unlike upsertCounters this can never insert a
     * phantom torrent row for a peer referencing a deleted torrent.
     *
     * @param  array<int, int>  $torrentIds
     * @param  array<int, array{seeders?: int, leechers?: int}>  $counts  keyed by torrent id
     */
    public function resyncPeerCounters(array $torrentIds, array $counts): int
    {
        $updated = 0;
        foreach ($torrentIds as $id) {
            $id = (int) $id;
            $updated += Torrent::query()->where('id', $id)->update([
                'seeders' => (int) ($counts[$id]['seeders'] ?? 0),
                'leechers' => (int) ($counts[$id]['leechers'] ?? 0),
            ]);
        }

        return $updated;
    }
}
