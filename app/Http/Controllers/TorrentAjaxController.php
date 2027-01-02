<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\Repositories\TorrentAjaxRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UserPrivacy;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\TorrentModerationRepository;
use App\Services\PermissionChecker;
use App\Support\Cast;
use App\Support\Category;
use App\Support\Format;
use App\Support\Html\SafeHtml;
use App\Support\Ratio;
use App\Support\Strings;
use App\Support\Time;
use App\Support\Torrent\FileBadge;
use App\Support\UserDisplay;
use App\ViewModels\Torrent\PeerTableFactory;
use App\ViewModels\Torrent\UserTorrentListVmFactory;
use App\ViewModels\ViewFileListRow;
use App\ViewModels\ViewFileListViewModel;
use App\ViewModels\ViewsnatchesPageViewModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class TorrentAjaxController extends BasePageController
{
    public function __construct(private readonly PermissionChecker $permissionChecker, private readonly UserRepositoryInterface $userRepository,
        protected ActorContext $actor,
        protected TorrentAjaxRepositoryInterface $torrentAjaxRepository,
        protected PeerTableFactory $peerTableFactory,
        protected UserTorrentListVmFactory $userTorrentListVmFactory,
    ) {}

    /**
     * Audit5 N13: every endpoint keyed by torrent id must enforce the same
     * view policy as the details page — file/peer/snatch lists of banned or
     * unapproved torrents are not public data.
     */
    private function torrentViewAllowed(int $torrentId): bool
    {
        $torrent = Torrent::find($torrentId);
        if (! $torrent instanceof Torrent) {
            return false;
        }

        $user = Auth::guard('nexus-web')->user();
        if (! $user instanceof User) {
            return false;
        }

        return Gate::forUser($user)->allows('view', $torrent);
    }

    public function viewFileList(Request $request): Response|RedirectResponse
    {
        $torrentId = Cast::toInt($request->input('id', 0));
        if ($torrentId <= 0) {
            return response('', 400, ['Content-Type' => 'text/html; charset=utf-8']);
        }
        if (! $this->torrentViewAllowed($torrentId)) {
            return response('', 403, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        $files = $this->torrentAjaxRepository->fileList($torrentId)
            ->map(function ($fileRow): ViewFileListRow {
                /** @var array{filename?: string, size?: int|float|string} $fileArr */
                $fileArr = (array) $fileRow;

                return new ViewFileListRow(
                    badge: FileBadge::forFilename(Cast::toStr($fileArr['filename'] ?? null)),
                    filename: Cast::toStr($fileArr['filename'] ?? null),
                    size: Format::size(Cast::toFloat($fileArr['size'] ?? null)),
                );
            })
            ->all();

        return response()->view('viewfilelist.index', ['vm' => new ViewFileListViewModel(array_values($files))], 200, [
            'Expires' => 'Mon, 26 Jul 1997 05:00:00 GMT',
            'Last-Modified' => gmdate('D, d M Y H:i:s').' GMT',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    public function viewPeerList(Request $request): Response|RedirectResponse
    {
        $torrentId = Cast::toInt($request->input('id', 0));
        if ($torrentId <= 0) {
            return response('', 400, ['Content-Type' => 'text/html; charset=utf-8']);
        }
        if (! $this->torrentViewAllowed($torrentId)) {
            return response('', 403, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        $actor = $this->actor->toLegacyArray();
        $currentUser = $this->actor->user;

        $headers = [
            'Expires' => 'Mon, 26 Jul 1997 05:00:00 GMT',
            'Last-Modified' => gmdate('D, d M Y H:i:s').' GMT',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Content-Type' => 'text/html; charset=utf-8',
        ];

        /** @var array{seeders: array<array<string, mixed>>, leechers: array<array<string, mixed>>, torrent: array<string, mixed>, privacyData: array<int, string>, showLocationColumn: bool, enablelocationTweak: mixed, peerIpInfo: array<int, list<array<string, string>>>, usernameHtmlMap: array<int, SafeHtml>, ...} $data */
        $data = $this->torrentAjaxRepository->peerList($torrentId, $currentUser);
        $curUserArr = $actor;

        $data['seederTable'] = $this->peerTableFactory->buildTable((string) (__('viewpeerlist.text_seeders')), $data['seeders'], $data['torrent'], $data['privacyData'], $data['showLocationColumn'], $data['enablelocationTweak'], $data['peerIpInfo'], $data['usernameHtmlMap'], $curUserArr);
        $data['leecherTable'] = $this->peerTableFactory->buildTable((string) (__('viewpeerlist.text_leechers')), $data['leechers'], $data['torrent'], $data['privacyData'], $data['showLocationColumn'], $data['enablelocationTweak'], $data['peerIpInfo'], $data['usernameHtmlMap'], $curUserArr);

        return response()->view('viewpeerlist.document', $data, 200, $headers);
    }

    public function viewSnatches(Request $request): View|RedirectResponse|Response
    {
        $torrentId = Cast::toInt($request->input('id', 0));
        if ($torrentId <= 0) {
            return redirect('/web/torrents');
        }
        if (! $this->torrentViewAllowed($torrentId)) {
            return redirect('/web/torrents');
        }

        /** @var array{snatchedRows?: iterable<int, mixed>, ...} $data */
        $data = $this->torrentAjaxRepository->snatchList($torrentId);
        $actor = $this->actor->toLegacyArray();
        $data['rows'] = $this->decorateSnatchRows(
            $data['snatchedRows'] ?? collect(),
            (int) ($this->actor->id)
        );
        $data['canViewConfidential'] = Permission::can(PermissionEnum::VIEW_USER_CONFIDENTIAL_INFO);
        unset($data['snatchedRows']);

        return $this->renderPage($request, 'viewsnatches', true, ['vm' => ViewsnatchesPageViewModel::fromPageData($data)]);
    }

    /**
     * @param  iterable<int, mixed>  $snatchedRows
     * @return list<array<string, mixed>>
     */
    private function decorateSnatchRows(iterable $snatchedRows, int $currentUserId): array
    {
        $perSecond = (string) (__('viewsnatches.text_per_second'));
        $snatchedRows = collect($snatchedRows);
        UserDisplay::preload($snatchedRows->pluck('userid')->map(fn ($id) => Cast::toInt($id))->values()->all());
        $rows = [];
        foreach ($snatchedRows as $snatchRow) {
            /** @var array{downloaded: int|float, uploaded: int|float, seedtime: int|float, leechtime: int|float, userid: int|string, ip?: string, completedat: string, last_action: string} $arr */
            $arr = (array) $snatchRow;
            $ratioText = '---';
            $ratioClass = null;
            if ($arr['downloaded'] > 0) {
                $ratioText = number_format($arr['uploaded'] / $arr['downloaded'], 3);
                $ratioClass = Ratio::colorClass($ratioText);
            } elseif ($arr['uploaded'] > 0) {
                $ratioText = (string) (__('viewsnatches.text_inf'));
            }
            $uprate = $arr['seedtime'] > 0
                ? Format::size($arr['uploaded'] / ($arr['seedtime'] + $arr['leechtime']))
                : Format::size(0);
            $downrate = $arr['leechtime'] > 0
                ? Format::size($arr['downloaded'] / $arr['leechtime'])
                : Format::size(0);

            $userrow = UserDisplay::row($arr['userid']);
            $privacy = is_array($userrow) ? Cast::toStr($userrow['privacy'] ?? null) : '';
            $anonymous = UserPrivacy::isStrong($privacy);
            $revealName = $anonymous
                && (Permission::can(PermissionEnum::VIEW_ANONYMOUS) || (int) $arr['userid'] === $currentUserId);

            $rows[] = [
                'highlight' => $currentUserId == $arr['userid'],
                'anonymous' => $anonymous,
                'revealName' => $revealName,
                'name' => UserDisplay::username($arr['userid']),
                'ip' => Cast::toStr($arr['ip'] ?? null),
                'trafficUp' => Format::size((float) $arr['uploaded']).'@'.$uprate.$perSecond,
                'trafficDown' => Format::size((float) $arr['downloaded']).'@'.$downrate.$perSecond,
                'ratioText' => $ratioText,
                'ratioClass' => $ratioClass,
                'seedtime' => Format::prettyTimeWithLocale((float) $arr['seedtime']),
                'leechtime' => Format::prettyTimeWithLocale((float) $arr['leechtime']),
                'completedAt' => Time::formatHtml($arr['completedat'], true, false),
                'lastAction' => Time::formatHtml($arr['last_action'], true, false),
                'reportUserId' => (int) $arr['userid'],
                'reportLinked' => ! UserPrivacy::isStrong($privacy) || Permission::can(PermissionEnum::VIEW_ANONYMOUS),
            ];
        }

        return $rows;
    }

    public function getUserTorrentListAjax(Request $request): Response|RedirectResponse
    {
        $targetUserId = Cast::toInt($request->input('userid', 0));
        $type = Cast::toStr($request->input('type', ''));

        if ($targetUserId <= 0 || ! in_array($type, ['uploaded', 'seeding', 'leeching', 'completed', 'incomplete'], true)) {
            return response('', 400, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        $actor = $this->actor->toLegacyArray();
        $currentUser = $this->actor->user;

        if ($currentUser === null || (! $this->permissionChecker->userCan(PermissionEnum::TORRENT_HISTORY->value, false, $currentUser->id) && $currentUser->id !== $targetUserId)) {
            return response('', 403, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        $page = Cast::toInt($request->input('page', 0));

        $headers = [
            'Expires' => 'Mon, 26 Jul 1997 05:00:00 GMT',
            'Last-Modified' => gmdate('D, d M Y H:i:s').' GMT',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Content-Type' => 'text/html; charset=utf-8',
        ];

        /** @var array{rows: iterable<int, mixed>, count: int, seedTimeAndUploaded: mixed, torrentRep: TorrentModerationRepository, total_size: int|float|string, ...} $data */
        $data = $this->torrentAjaxRepository->userTorrentList($targetUserId, $type, $page, $currentUser);

        $data['userTorrentListVm'] = ($data['count'] > 0 && ! empty($data['rows']))
            ? $this->userTorrentListVmFactory->build($data['rows'], $type, $targetUserId, $actor, $data['seedTimeAndUploaded'], $data['torrentRep'])
            : null;

        $hasData = (bool) ($data['total_size'] || $data['count']);
        $summaryText = (__('getusertorrentlistajax.text_record')).Strings::addS($data['count']);
        if ($data['total_size']) {
            $summaryText .= (__('getusertorrentlistajax.text_total_size')).Format::size((float) $data['total_size']);
        }

        $data['hasData'] = $hasData;
        $data['summaryCount'] = (int) $data['count'];
        $data['summaryText'] = $summaryText;

        return response()->view('getusertorrentlistajax.index', $data, 200, $headers);
    }

    /**
     * Maps a file extension to a category used for badge color.
     */
    public function searchSuggest(Request $request): Response|RedirectResponse
    {
        $searchstr = Cast::toStr($request->input('q', ''));
        if ($searchstr === '') {
            return response((string) json_encode([], JSON_UNESCAPED_UNICODE), 200, ['Content-Type' => 'application/json; charset=utf-8']);
        }

        return response(
            (string) json_encode($this->torrentAjaxRepository->searchSuggest($searchstr), JSON_UNESCAPED_UNICODE),
            200,
            ['Content-Type' => 'application/x-suggestions+json; charset=utf-8']
        );
    }

    public function autocompleteTorrents(Request $request): Response|RedirectResponse|JsonResponse
    {
        $query = Cast::toStr($request->input('q', ''));
        if ($query === '') {
            return response()->json(['torrents' => []]);
        }

        $userId = Cast::toInt($this->actor->toLegacyArray()['id'] ?? null);
        $user = $this->userRepository->findById($userId);

        if ($user === null) {
            return response()->json(['torrents' => []]);
        }

        return response()->json($this->torrentAjaxRepository->autocompleteTorrents($query, $user));
    }
}
