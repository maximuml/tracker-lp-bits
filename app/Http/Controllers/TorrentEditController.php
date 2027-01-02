<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\Repositories\TagRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Http\Requests\TorrentEditRequest;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\HitAndRunRepository;
use App\Repositories\SearchBoxSchemaBuilder;
use App\Repositories\TorrentDetailRepository;
use App\Repositories\TorrentEditRepository;
use App\Support\Cast;
use App\Support\Category;
use App\Support\Config\SiteConfig;
use App\Support\CustomField;
use App\Support\Format;
use App\Support\Html;
use App\Support\Html\SafeHtml;
use App\Support\Http\SafeReturnUrl;
use App\Support\Locale;
use App\Support\YesNo;
use App\ViewModels\Torrent\TorrentEditPageViewModel;
use App\ViewModels\Torrent\TorrentEditPickViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class TorrentEditController extends Controller
{
    public function __construct(private readonly TorrentRepositoryInterface $torrentRepository,
        private readonly SearchBoxSchemaBuilder $searchBoxSchemaBuilder,
        private readonly TagRepositoryInterface $tagRepository,
        private readonly HitAndRunRepository $hitAndRunRepository,
        private readonly ActorContext $actor,
        private readonly TorrentDetailRepository $torrentDetailRepository,
        private readonly CustomField $customField,
    ) {}

    public function legacy(Request $request): View|RedirectResponse
    {
        $user = Auth::guard('nexus-web')->user();
        if (! $user instanceof User) {
            $qs = $request->getQueryString();

            return redirect('/edit'.($qs ? '?'.$qs : ''));
        }

        $id = Cast::toInt($request->input('id', 0));
        if ($id <= 0) {
            abort(404);
        }

        $torrent = $this->torrentRepository->findById($id);
        if (! $torrent instanceof Torrent) {
            abort(404);
        }

        $row = $this->torrentDetailRepository->getTorrent($id);
        if (empty($row)) {
            abort(404);
        }
        $sectionmode = Cast::toInt($row['search_box_id'] ?? null);
        $row['cat_mode'] = $sectionmode;

        $currentUser = $this->actor->user?->toLegacyArray();
        $headTitle = (__('edit.head_edit_torrent')).'"'.Cast::toStr($row['name'] ?? null).'"';
        $cats = Category::listByModeWithContext($sectionmode);

        $canEdit = $this->actor->id === Cast::toInt($row['owner'] ?? null)
            || Permission::can(PermissionEnum::TORRENT_MANAGE);

        $priceRow = null;
        if (Permission::can(PermissionEnum::TORRENT_SET_PRICE) && SiteConfig::current()->torrent->paidTorrentEnabled()) {
            $maxPrice = SiteConfig::current()->torrent->maxPrice();
            $priceRow = [
                'value' => Cast::toStr($row['price'] ?? null),
                'placeholder' => $maxPrice > 0
                    ? Locale::trans('label.torrent.max_price_help', ['max_price' => $maxPrice], null)
                    : '',
                'help' => Locale::trans('label.torrent.price_help', ['tax_factor' => SiteConfig::current()->torrent->taxFactor() * 100 .'%'], null),
            ];
        }

        $showVisibleCheck = Permission::can(PermissionEnum::TORRENT_MANAGE);
        $showAnonymousCheck = Permission::can(PermissionEnum::BE_ANONYMOUS) || $showVisibleCheck;

        $pick = null;
        if (Permission::can(PermissionEnum::TORRENT_SET_STICKY)) {
            $promotionOptions = Permission::can(PermissionEnum::TORRENT_ON_PROMOTION)
                ? Html::promotionSelection(Cast::toInt($row['sp_state'] ?? null), 0)
                : null;

            $posStates = [];
            foreach (Torrent::listPosStates() as $key => $value) {
                /** @var array{text: string} $value */
                $posStates[] = ['key' => (string) $key, 'text' => $value['text']];
            }

            $addedTimeStamp = strtotime(Cast::toStr($row['added'] ?? null));
            $promotionDurations = [];
            foreach ([900, 1800, 3600, 5400, 7200, 14400, 21600, 28800, 43200, 64800, 86400, 129600, 259200, 604800, 1296000, 2592000, 7776000, 15552000, 31104000] as $seconds) {
                $promotionDurations[] = [
                    'value' => date('Y-m-d H:i:s', $addedTimeStamp + $seconds),
                    'label' => Format::prettyTimeWithLocale($seconds),
                ];
            }

            $pick = new TorrentEditPickViewModel(
                promotionOptions: $promotionOptions,
                promotionTimeType: Cast::toInt($row['promotion_time_type'] ?? null),
                promotionUntil: $row['promotion_until'] > $row['added'] ? Cast::toStr($row['promotion_until'] ?? null) : '',
                promotionDurations: $promotionDurations,
                posStates: $posStates,
                posStateSelected: Cast::toStr($row['pos_state'] ?? null),
                posStateUntil: Cast::toStr($row['pos_state_until'] ?? null),
                specialLabel: (string) (__('edit.row_special_torrent')),
                positionLabel: html_entity_decode((string) (__('edit.row_torrent_position')), ENT_QUOTES | ENT_HTML401, 'UTF-8'),
                deadlineLabel: SafeHtml::fromPlainText(Locale::trans('label.deadline', [], null)."\u{00a0}"),
            );
        }

        $showDeleteForm = Permission::can(PermissionEnum::TORRENT_DELETE) && Permission::can(PermissionEnum::TORRENT_MANAGE);

        return view('torrent.edit', [
            'vm' => new TorrentEditPageViewModel(
                torrentId: $id,
                torrentRow: $row,
                currentUser: $currentUser,
                headTitle: $headTitle,
                tagIds: $this->torrentDetailRepository->getTagIds($id),
                cats: $cats,
                returnto: Cast::toStr($request->input('returnto', '')),
                requestUri: is_string($request->server('REQUEST_URI')) ? $request->server('REQUEST_URI') : '',
                taxonomySelect: $this->searchBoxSchemaBuilder->renderTaxonomySelect($sectionmode, $row),
                tagCheckbox: $this->tagRepository->renderCheckbox($sectionmode, (array) $this->torrentDetailRepository->getTagIds($id)),
                customFieldsHtml: $this->customField->renderOnUploadPage($id, $sectionmode),
                hitAndRunHtml: $this->hitAndRunRepository->renderOnUploadPage($row['hr'] ?? 0, $sectionmode),
                canEdit: $canEdit,
                priceRow: $priceRow,
                sectionMode: $sectionmode,
                showVisibleCheck: $showVisibleCheck,
                visibleChecked: YesNo::isYes($row['visible'] ?? null),
                showAnonymousCheck: $showAnonymousCheck,
                anonymousChecked: YesNo::isYes($row['anonymous'] ?? null),
                pick: $pick,
                showDeleteForm: $showDeleteForm,
                descrContent: Cast::toStr($row['descr'] ?? null),
                technicalInfoEnabled: SiteConfig::current()->main->enableTechnicalInfo(),
                modeClass: 'mode_'.$sectionmode,
                showReplaceFile: Permission::can(PermissionEnum::TORRENT_MANAGE),
            ),
        ]);
    }

    public function legacyUpdate(TorrentEditRequest $request, TorrentEditRepository $repository): RedirectResponse
    {
        $torrent = $repository->update($request);

        $id = $torrent->id;
        $defaultUrl = "/web/details/$id?edited=1";
        $returl = $request->input('returnto', $defaultUrl);

        return redirect(SafeReturnUrl::filter(trim(Cast::toStr($returl)), $defaultUrl));
    }
}
