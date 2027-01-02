<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\TagRepositoryInterface;
use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\TorrentApprovalStatus;
use App\Models\Torrent;
use App\Models\TorrentOperationLog;
use App\Models\User;
use App\Repositories\TorrentDetailRepository;
use App\Repositories\TorrentPurchaseRepository;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\CurrentUser;
use App\Support\CustomField;
use App\Support\Format;
use App\Support\Html\SafeHtml;
use App\Support\Http\SafeReturnUrl;
use App\Support\Logger;
use App\Support\Pagination;
use App\Support\Strings;
use App\Support\Torrent\BdInfoExtra;
use App\Support\Torrent\TechnicalInformation;
use App\Support\TorrentBookmark;
use App\ViewModels\Torrent\TorrentDetailsPageViewModel;
use App\ViewModels\Torrent\TorrentDetailsViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class TorrentDetailsController extends Controller
{
    private TorrentDownloadRepositoryInterface $downloadRepository;

    private TagRepositoryInterface $tagRepository;

    private TorrentDetailRepository $torrentDetailRepository;

    private CurrentUser $currentUser;

    private TorrentDetailsViewFactory $detailsViewFactory;

    private ?NexusCache $cache;

    public function __construct(private readonly TorrentPurchaseRepository $torrentPurchaseRepository, private readonly TorrentRepositoryInterface $torrentRepository,
        TorrentDownloadRepositoryInterface $downloadRepository,
        TagRepositoryInterface $tagRepository,
        TorrentDetailRepository $torrentDetailRepository,
        CurrentUser $currentUser,
        TorrentDetailsViewFactory $detailsViewFactory,
        ?NexusCache $cache = null
    ) {
        $this->downloadRepository = $downloadRepository;
        $this->tagRepository = $tagRepository;
        $this->torrentDetailRepository = $torrentDetailRepository;
        $this->currentUser = $currentUser;
        $this->detailsViewFactory = $detailsViewFactory;
        $this->cache = $cache;
    }

    public function show(Request $request, int $id, CustomField $customField): View|RedirectResponse|Response
    {
        if ($id <= 0) {
            abort(404);
        }

        $user = Auth::guard('nexus-web')->user();
        if (! $user instanceof User) {
            return redirect('/login?returnto='.urlencode($request->fullUrl()));
        }

        $torrent = $this->torrentRepository->findById($id);
        if (! $torrent instanceof Torrent) {
            abort(404);
        }

        Gate::forUser($user)->authorize('view', $torrent);

        if ($this->cache === null) {
            $query = $request->query->all();
            unset($query['id']);

            return redirect('/web/details/'.$id.($query ? '?'.http_build_query($query) : ''));
        }

        $row = $this->torrentDetailRepository->getTorrent($id);
        if (empty($row)) {
            Logger::writeWithContext((string) "TorrentDetailsRepository getTorrent empty: {$id}", (string) 'info', (bool) false);
            abort(404);
        }

        $this->currentUser->promoteIfAbsent($user);
        $currentUser = ActorContext::current()->toLegacyArray();

        $headTitle = empty($request->input('cmtpage'))
            ? (__('details.head_details_for_torrent')).'"'.Cast::toStr($row['name'] ?? null).'"'
            : (__('details.head_comments_for_torrent')).'"'.Cast::toStr($row['name'] ?? null).'"';

        $denyLog = $row['approval_status'] == TorrentApprovalStatus::DENY->value
            ? $this->torrentDetailRepository->getLatestApprovalDenyLog($id)
            : null;

        $hasBuy = $this->torrentPurchaseRepository->hasBuySuccess(ActorContext::current()->id, $id);

        $requestFlags = [
            'hit' => $request->has('hit'),
            'cmtpage' => $request->has('cmtpage'),
            'uploaded' => $request->has('uploaded'),
            'edited' => $request->has('edited'),
            'existed' => $request->has('existed'),
            'returnto' => ($returnto = Cast::toStr($request->input('returnto', ''))) === ''
                ? ''
                : SafeReturnUrl::filter($returnto, '/'),
            'dllist' => Cast::toInt($request->input('dllist', 0)) === 1,
        ];

        if ($requestFlags['hit']) {
            $this->torrentDetailRepository->incrementViews($id);
        }

        $headers = [];
        if ($requestFlags['uploaded']) {
            $headers['Refresh'] = "1; url=/download?id={$id}";
        }

        $tagIds = $this->torrentDetailRepository->getTagIds($id);

        $viewData = $this->buildDetailsViewData($id, $row, $currentUser, $denyLog, $hasBuy, $tagIds, $requestFlags, $customField);

        /** @var array{id: int, ...} $viewModelArgs */
        $viewModelArgs = array_merge([
            'id' => $id,
            'torrentId' => $id,
            'torrentRow' => $row,
            'user' => $user,
            'currentUser' => $currentUser,
            'headTitle' => $headTitle,
            'tagIds' => $tagIds,
            'denyLog' => $denyLog,
            'hasBuy' => $hasBuy,
            'requestFlags' => $requestFlags,
            'torrentBookmarked' => ActorContext::current()->id > 0
                && TorrentBookmark::isBookmarked($this->cache, ActorContext::current()->id, $id),
        ], $viewData);

        return response()->view('torrent.details', [
            'vm' => new TorrentDetailsPageViewModel(...$viewModelArgs), // @phpstan-ignore argument.type (spread array_merge теряет точные типы ключей)
        ], 200, $headers);
    }

    /**
     * @param  array<int|string, mixed>  $row
     * @param  array<int|string, mixed>  $currentUser
     * @param  array<int, int>  $tagIds
     * @param  array<string, mixed>  $requestFlags
     * @return array<string, mixed>
     */
    private function buildDetailsViewData(int $id, array $row, array $currentUser, ?TorrentOperationLog $denyLog, bool $hasBuy, array $tagIds, array $requestFlags, CustomField $customField): array
    {
        $tagHtml = $this->tagRepository->renderSpan(Cast::toInt($row['search_box_id'] ?? null), $tagIds);
        $downloadUrl = $this->downloadRepository->getDownloadUrl($id, $currentUser);
        $customFieldsHtml = $customField->renderOnTorrentDetailsPage($id, Cast::toInt($row['search_box_id'] ?? null));

        $technicalInfoResult = null;
        if (SiteConfig::current()->main->enableTechnicalInfo() && ! empty($row['technical_info'])) {
            $escaped = Strings::escapeHtml(Cast::toStr($row['technical_info'] ?? null));
            $technicalData = is_string($escaped) ? $escaped : '';
            $isBdInfo = false;
            if (! empty($technicalData)) {
                $firstLine = (string) strtok($technicalData, "\n");
                if (
                    str_contains($firstLine, 'DISC INFO')
                    || str_contains($firstLine, 'Disc Title')
                    || str_contains($firstLine, 'Disc Label')
                ) {
                    $isBdInfo = true;
                }
            }

            if ($isBdInfo) {
                $technicalInfo = new BdInfoExtra($technicalData);
            } else {
                $technicalInfo = new TechnicalInformation($technicalData);
            }

            $technicalInfoResult = $technicalInfo->renderOnDetailsPage();
        }

        $rawDescr = Cast::toStr($row['descr'] ?? null);
        $screenshots = [];
        if (preg_match_all('/\[img\](?<url>[^<\[\s]+)\[\/img\]/i', $rawDescr, $m) > 0) {
            foreach (array_unique($m['url']) as $shotUrl) {
                if (count($screenshots) >= 4) {
                    break;
                }
                if (preg_match('/^(https?:)?\/\//i', $shotUrl) === 1 || str_starts_with($shotUrl, '/')) {
                    $screenshots[] = $shotUrl;
                }
            }
            foreach ($screenshots as $shotUrl) {
                $rawDescr = preg_replace('/\[img\]\s*'.preg_quote($shotUrl, '/').'\s*\[\/img\]/i', '', $rawDescr) ?? $rawDescr;
            }
            if (stripos($rawDescr, '[img') === false) {
                $rawDescr = preg_replace('/\[(?:b|u|i|size(?:=[^\]]*)?)\]\s*(?:screenshots?|screen shots?|screens?)\s*:?\s*\[\/(?:b|u|i|size)\]\s*/i', '', $rawDescr) ?? $rawDescr;
            }
        }

        $descr = $rawDescr !== '' ? Format::formatComment($rawDescr) : '';
        $showDescription = ! ActorContext::current()->no('showdescription') && $descr !== '';

        $details = $this->detailsViewFactory->build(
            $id, $row, $currentUser, $denyLog, $hasBuy, $requestFlags
        );
        $commentPagerTop = SafeHtml::fromPlainText('');
        $commentPagerBottom = SafeHtml::fromPlainText('');
        $commentPager = [];
        $commentCount = 0;
        $commentsEnabled = ! ActorContext::current()->no('showcomment');
        if ($commentsEnabled) {
            $commentCount = $this->torrentDetailRepository->getCommentCount($id);
            if ($commentCount > 0) {
                [$commentPagerTop, $commentPagerBottom, , , , , $commentPager] = Pagination::pager(
                    10, $commentCount, "/web/details/$id?cmtpage=1&", ['lastpagedefault' => 1], 'page'
                );
            }
        }

        return [
            'details' => $details,
            'tagHtml' => $tagHtml,
            'downloadUrl' => $downloadUrl,
            'customFieldsHtml' => $customFieldsHtml,
            'technicalInfoResult' => $technicalInfoResult,
            'descrRaw' => $rawDescr,
            'screenshots' => $screenshots,
            'showDescription' => $showDescription,
            'torrentNamePrefix' => SiteConfig::current()->main->torrentNamePrefix(),
            'commentCount' => $commentCount,
            'commentPagerTop' => $commentPagerTop,
            'commentPagerBottom' => $commentPagerBottom,
            'commentPager' => $commentPager,
            'commentsEnabled' => $commentsEnabled,
        ];
    }
}
