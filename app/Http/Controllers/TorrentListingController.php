<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\Auth\ActorContext;
use App\Enums\TorrentListView;
use App\Models\User;
use App\Repositories\TorrentSearchRepository;
use App\Support\Cache;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\CurrentUser;
use App\Support\Html\SafeHtml;
use App\Support\RequestContext;
use App\Support\UserDisplay;
use App\ViewModels\TorrentListViewFactory;
use App\ViewModels\TorrentSearchPanelFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TorrentListingController extends Controller
{
    public function __construct(
        private readonly CurrentUser $currentUser,
        private readonly TorrentSearchRepository $torrentSearchRepository,
        private readonly ?NexusCache $cache,
        private readonly TorrentListViewFactory $torrentListFactory,
        private readonly TorrentSearchPanelFactory $searchPanelFactory,
        private readonly RequestContext $requestContext,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        if ($this->cache === null) {
            return redirect('/web/torrents?'.http_build_query($request->query->all()));
        }

        $user = Auth::guard('nexus-web')->user();
        if (! $user instanceof User) {
            return redirect('/login?returnto='.urlencode($request->fullUrl()));
        }

        $this->currentUser->promoteIfAbsent($user);
        $currentUser = ActorContext::current()->toLegacyArray();

        $viewMode = TorrentListView::resolve($request->query('view'), (string) ($user->torrents_view ?? 'list'));
        if ($request->query('view') !== null && $viewMode->value !== $user->torrents_view) {
            $user->torrents_view = $viewMode->value;
            $user->save();
            Cache::clearUser($user->id, (string) $user->passkey);
        }

        /** @var array<string, mixed> $listingQuery */
        $listingQuery = $request->query->all();
        $data = $this->torrentSearchRepository->getListingData($listingQuery, $this->requestContext->getScript());
        foreach (['pagertop', 'pagerbottom'] as $pagerKey) {
            $data[$pagerKey] = ($data[$pagerKey] ?? null) instanceof SafeHtml ? $data[$pagerKey] : SafeHtml::fromPlainText(Cast::toStr($data[$pagerKey] ?? null));
        }
        $data['bookmarkedUsername'] = UserDisplay::username(ActorContext::current()->id);
        /** @var array<int, array<string, mixed>> $listingRows */
        $listingRows = (array) ($data['rows'] ?? []);
        $data['listVm'] = $this->torrentListFactory->create(
            $listingRows,
            Cast::toInt($data['sectiontype'] ?? null),
            $viewMode,
        );
        /** @var array<string, mixed> $curuserData */
        $curuserData = (array) ($data['CURUSER'] ?? []);
        /** @var array<string, mixed> $panelQuery */
        $panelQuery = $request->query->all();
        /** @var list<string> $hotSearches */
        $hotSearches = (array) ($data['hotSearches'] ?? []);
        $data['panelVm'] = $this->searchPanelFactory->create(
            Cast::toInt($data['sectiontype'] ?? null),
            (string) ($request->getQueryString() ?? ''),
            isset($curuserData['notifs']) ? Cast::toStr($curuserData['notifs']) : null,
            $hotSearches,
            $panelQuery,
            (bool) ($data['showApprovalStatusFilter'] ?? false),
        );

        return view('torrents.index', $data);
    }
}
