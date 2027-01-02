<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\TorrentApprovalStatus;
use App\Enums\TorrentPosState;
use App\Models\SearchBox;
use App\Services\PasskeyUserLookup;
use App\Services\PermissionChecker;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Format;
use App\Support\Locale;
use App\Support\Log;
use App\Support\RedisGuard;
use App\Support\RequestValues;
use App\Support\Strings;
use App\Support\TorrentBookmark;
use App\Support\Url;
use App\Support\UserDisplay;
use App\ViewModels\Rss\TorrentRssItem;
use App\ViewModels\Rss\TorrentRssViewModel;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;

class TorrentRssController extends BasePageController
{
    private TorrentRepositoryInterface $torrentRepository;

    private TorrentDownloadRepositoryInterface $downloadRepository;

    public function __construct(private readonly UserRepositoryInterface $userRepository, private readonly PermissionChecker $permissionChecker,
        TorrentRepositoryInterface $torrentRepository,
        TorrentDownloadRepositoryInterface $downloadRepository,
        private readonly ActorContext $actor,
        private readonly NexusCache $cache,
    ) {
        $this->torrentRepository = $torrentRepository;
        $this->downloadRepository = $downloadRepository;
    }

    public function torrentrss(Request $request): Response
    {
        $cache = $this->cache;
        $currentUser = $this->actor->toLegacyArray();
        $passkey = Cast::toStr($request->input('passkey') ?? $this->actor->passkey ?? '');

        if ($passkey === '') {
            return response('require passkey', 400, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $exactParams = ['inclbookmarked', 'paid', 'rows', 'icat', 'ismalldescr', 'isize', 'iuplder', 'search', 'search_mode', 'sticky', 'linktype'];
        $filteredQuery = [];
        foreach ($request->query->all() as $key => $value) {
            if (in_array($key, $exactParams, true)) {
                $filteredQuery[$key] = $value;

                continue;
            }
            if (preg_match('/^(cat|sou|med|cod|sta|pro|tea|aud)\d+$/', $key)) {
                $filteredQuery[$key] = $value;
            }
        }

        $cacheKey = 'nexus_rss:'.hash('sha256', $passkey).':'.hash('xxh128', http_build_query($filteredQuery));
        $cacheData = RedisGuard::attempt(static fn () => Cache::get($cacheKey));
        if ($cacheData && config('app.env') !== 'local') {
            Log::writeWithContext('rss get from cache');

            return response(Cast::toStr($cacheData), 200, ['Content-Type' => 'text/xml; charset=utf-8']);
        }

        $showrows = Cast::toInt($request->input('rows', 0));
        if ($showrows < 1 || $showrows > 50) {
            $showrows = 50;
        }

        $paidFilter = '0';
        if ($request->input('paid') !== null && in_array(Cast::toStr($request->input('paid')), ['0', '1', '2'], true)) {
            $paidFilter = Cast::toStr($request->input('paid'));
        }

        $baseQuery = $this->torrentRepository->newRssBaseQuery();

        $dllink = false;
        $inclbookmarked = 0;
        /** @var array<string, mixed> $rssUser */
        $rssUser = (array) RedisGuard::remember(PasskeyUserLookup::userCacheKey($passkey, 'rss'), 3600, function () use ($passkey) {
            return $this->userRepository->findByPasskey($passkey, ['id', 'enabled', 'parked', 'passkey'])?->toArray() ?? [];
        });

        if (empty($rssUser)) {
            return response('invalid passkey', 400, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        if (! $rssUser['enabled'] || $rssUser['parked']) {
            return response('account disabed or parked', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        if ($request->input('linktype') === 'dl') {
            $dllink = true;
        }

        $inclbookmarked = Cast::toInt($request->input('inclbookmarked', 0));
        if ($inclbookmarked === 1) {
            $bookmarkarray = TorrentBookmark::bookmarkArray($cache, Cast::toInt($rssUser['id'] ?? null));
            // An empty bookmark set must yield an empty feed — without the
            // guard the whereIn is skipped and the user receives every
            // torrent on the tracker.
            if ($bookmarkarray === []) {
                $baseQuery->whereRaw('1 = 0');
            } else {
                $baseQuery->whereIn('torrents.id', $bookmarkarray);
            }
        }

        if (! SiteConfig::current()->torrent->approvalStatusNoneVisible() && ! $this->permissionChecker->userCan(PermissionEnum::STAFF_MEMBER->value, false, Cast::toInt($rssUser['id'] ?? null))) {
            $baseQuery->where('torrents.approval_status', TorrentApprovalStatus::ALLOW->value);
        }

        $browseMode = SiteConfig::current()->main->browseCat();
        $allBrowseCategoryId = SearchBox::listCategoryId($browseMode);
        $baseQuery->whereIn('torrents.category', $allBrowseCategoryId);

        $baseQuery->where('torrents.visible', 1);

        if ($paidFilter === '0') {
            $baseQuery->where('torrents.price', 0);
        } elseif ($paidFilter === '1') {
            $baseQuery->where('torrents.price', '>', 0);
        }

        $applyRssFilter = function (Builder $query, string $tablename = 'sources', string $itemname = 'source', string $getname = 'sou') use ($request) {
            $items = \App\Support\SearchBox::itemListWithContext($tablename, 0);
            $ids = [];
            foreach ($items as $item) {
                $itemId = Cast::toInt($item['id'] ?? null);
                if ($request->input($getname.$itemId) !== null) {
                    $ids[] = $itemId;
                }
            }
            if (! empty($ids)) {
                $query->whereIn($itemname, $ids);
            }
        };

        $applyRssFilter($baseQuery, 'categories', 'category', 'cat');
        $applyRssFilter($baseQuery, 'sources', 'source', 'sou');
        $applyRssFilter($baseQuery, 'media', 'medium', 'med');
        $applyRssFilter($baseQuery, 'codecs', 'codec', 'cod');
        $applyRssFilter($baseQuery, 'standards', 'standard', 'sta');
        $applyRssFilter($baseQuery, 'processings', 'processing', 'pro');
        $applyRssFilter($baseQuery, 'audiocodecs', 'audiocodec', 'aud');

        $hasStickyFirst = false;
        $hasStickySecond = false;
        $hasStickyNormal = false;
        $noNormalResults = false;
        $prependIdArr = [];
        $prependRows = [];
        $normalRows = [];

        if ($request->input('sticky') !== null && $inclbookmarked === 0) {
            $stickyArr = explode(',', Cast::toStr($request->input('sticky')));
            $posStates = [];
            if (in_array('0', $stickyArr, true)) {
                $hasStickyNormal = true;
            }
            if (in_array('1', $stickyArr, true)) {
                $hasStickyFirst = true;
                $posStates[] = TorrentPosState::STICKY_FIRST->value;
            }
            if (in_array('2', $stickyArr, true)) {
                $hasStickySecond = true;
                $posStates[] = TorrentPosState::STICKY_SECOND->value;
            }
            if (! empty($posStates)) {
                $prependIdArr = $this->torrentRepository->pluckIdsByPosStates($posStates)->all();
            }
        }

        // Audit5 N18: sticky=0,1 must include normal torrents too — drop
        // them only when 0 is absent from the requested list.
        if (($hasStickyFirst || $hasStickySecond) && ! $hasStickyNormal) {
            $noNormalResults = true;
        }

        if (! $noNormalResults) {
            $normalQuery = clone $baseQuery;
            if ($hasStickyNormal) {
                $normalQuery->where('torrents.pos_state', TorrentPosState::NONE->value);
            }
            // toSql() keeps placeholders as "?", so hashing SQL alone
            // collides across different category/bookmark binding sets —
            // include the bindings in the key material.
            $normalCacheKey = sprintf('nexus_rss:normal:%s', hash('xxh128', $normalQuery->toSql().':'.json_encode($normalQuery->getBindings()).':'.$showrows));
            /** @var list<array{id: int|string, owner: int|string, anonymous: int|string, category_name: string|null, name: string, size: int|float|string, descr: string|null, category: int|string, info_hash: string, added: string}> $normalRows */
            $normalRows = RedisGuard::remember($normalCacheKey, 300, function () use ($normalQuery, $showrows) {
                return $normalQuery->orderBy('torrents.id', 'desc')->limit($showrows)->get()->map(fn ($row) => (array) $row)->all();
            });
        }

        if (! empty($prependIdArr)) {
            $prependIds = array_map(static fn ($v): int => Cast::toInt($v), $prependIdArr);
            $prependIdStr = implode(',', $prependIds);
            $prependQuery = clone $baseQuery;
            $prependQuery->whereIn('torrents.id', $prependIds);
            $placeholders = implode(',', array_fill(0, count($prependIds), '?'));
            $prependCacheKey = sprintf('nexus_rss:prepend:%s', hash('xxh128', $prependQuery->toSql().':'.json_encode($prependQuery->getBindings()).':'.$prependIdStr));
            /** @var list<array{id: int|string, owner: int|string, anonymous: int|string, category_name: string|null, name: string, size: int|float|string, descr: string|null, category: int|string, info_hash: string, added: string}> $prependRows */
            $prependRows = RedisGuard::remember($prependCacheKey, 300, function () use ($prependQuery, $placeholders, $prependIds) {
                return $prependQuery->orderByRaw("FIELD(torrents.id, {$placeholders})", $prependIds)->get()->map(fn ($row) => (array) $row)->all();
            });
        }

        $list = [];
        foreach ($prependRows as $row) {
            $list[(int) $row['id']] = $row;
        }
        foreach ($normalRows as $row) {
            if (! isset($list[(int) $row['id']])) {
                $list[(int) $row['id']] = $row;
            }
        }

        $torrentRep = $this->torrentRepository;
        $baseUrl = Url::absolute(SiteConfig::current()->basic->baseUrl() ?: RequestValues::serverValue('HTTP_HOST', 'localhost'));
        $siteName = SiteConfig::current()->basic->siteName();
        $slogan = SiteConfig::current()->main->slogan();
        $siteEmail = SiteConfig::current()->main->siteEmail();
        $projectName = PROJECTNAME;
        $dateFounded = SiteConfig::current()->tweak->dateFounded();
        $year = substr($dateFounded, 0, 4);
        $yearFounded = $year !== '' ? $year : '2007';
        $copyright = 'Copyright (c) '.$siteName.' '.(date('Y') !== $yearFounded ? $yearFounded.'-' : '').date('Y').', all rights reserved';
        $httpHost = (string) (parse_url(Url::siteBase(), PHP_URL_HOST) ?: 'localhost');

        $hexEsc = function (array $matches) {
            return sprintf('%02x', ord(Cast::toStr($matches[0] ?? null)));
        };

        // Text rendered inside <![CDATA[ ]]> sections must not contain the
        // literal "]]>" terminator (torrent names and usernames are
        // user-controlled). Split it across two CDATA blocks so the value
        // displays verbatim but can never close the section early.
        $cdata = static fn (string $value): HtmlString => new HtmlString(str_replace(']]>', ']]]]><![CDATA[>', $value));

        $items = [];
        foreach ($list as $row) {
            $ownerInfo = UserDisplay::row(Cast::toInt($row['owner'] ?? null));
            $author = 'anonymous';
            if ($row['anonymous'] != 1) {
                if (! empty($ownerInfo)) {
                    $author = Cast::toStr($ownerInfo['username'] ?? null);
                } else {
                    $author = Locale::trans('nexus.user_not_exists', [], null);
                }
            }

            $itemurl = $baseUrl.'/web/details/'.Cast::toInt($row['id'] ?? null);
            if ($dllink) {
                $itemdlurl = $this->downloadRepository->getDownloadUrl(Cast::toInt($row['id'] ?? null), $rssUser);
            } else {
                $itemdlurl = $baseUrl.'/download?id='.Cast::toInt($row['id'] ?? null);
            }

            $title = '';
            if ($request->input('icat') !== null) {
                $title .= '['.($row['category_name'] ?? '').']';
            }
            $title .= is_scalar($row['name'] ?? null) ? (string) $row['name'] : '';
            if ($request->input('isize') !== null) {
                $title .= '['.Format::size((int) ($row['size'] ?? 0)).']';
            }
            if ($request->input('iuplder') !== null) {
                $title .= '['.$author.']';
            }

            $items[] = new TorrentRssItem(
                title: $cdata($title),
                url: $itemurl,
                content: $cdata((string) Format::formatComment((string) ($row['descr'] ?? ''), true, false, false, false)),
                author: $author,
                categoryId: (int) ($row['category'] ?? 0),
                categoryName: (string) ($row['category_name'] ?? ''),
                commentsUrl: $cdata($baseUrl.'/web/details/'.Cast::toInt($row['id'] ?? null).'?cmtpage=0#startcomments'),
                downloadUrl: $itemdlurl,
                size: (int) ($row['size'] ?? 0),
                guid: preg_replace_callback('/./s', $hexEsc, Strings::padHash(Cast::toStr($row['info_hash'] ?? null))) ?? '',
                pubDate: date('r', strtotime(Cast::toStr($row['added'] ?? 'now')) ?: time()),
            );
        }

        $xml = '<?xml version="1.0" encoding="utf-8"?>'
            .view('rss.torrents', ['vm' => new TorrentRssViewModel(
                channelTitle: $siteName.' Torrents',
                baseUrl: $cdata($baseUrl),
                description: $cdata('Latest torrents from '.$siteName.' - '.htmlspecialchars($slogan)),
                copyright: $copyright,
                siteEmail: $siteEmail,
                siteName: $siteName,
                pubDate: date('r'),
                projectName: $projectName,
                httpHost: $httpHost,
                items: $items,
            )])->render();

        Log::writeWithContext('rss cache generated');
        RedisGuard::attempt(static fn () => Cache::put($cacheKey, $xml, 300));

        return response($xml, 200, ['Content-Type' => 'text/xml; charset=utf-8']);
    }
}
