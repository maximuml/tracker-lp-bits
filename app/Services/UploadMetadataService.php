<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Permission;
use App\Contracts\Repositories\SearchBoxRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\TorrentApprovalStatus;
use App\Enums\TorrentPosState;
use App\Exceptions\NexusException;
use App\Exceptions\UploadValidationException;
use App\Http\Resources\SearchBoxResource;
use App\Models\Category;
use App\Models\SearchBox;
use App\Models\Setting;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\TorrentRepository;
use App\Repositories\TorrentUploadRepository;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Description;
use App\Support\Locale;
use App\Support\Time;
use Carbon\Carbon;
use Illuminate\Http\Request;

class UploadMetadataService
{
    public function __construct(
        private readonly SearchBoxRepositoryInterface $searchBoxRepository,
        private readonly TorrentUploadRepository $torrentUploadRepository,
        private readonly TorrentRepository $torrentRepository,
    ) {}

    /**
     * @return array{subCategories: array<string, mixed>, tags: array<int, mixed>}
     *
     * @throws NexusException
     */
    public function getSubCategoriesAndTags(Request $request, Category $category, bool $checkUploadPermission = true): array
    {
        $searchBoxRep = $this->searchBoxRepository;
        $sections = $searchBoxRep->listSections(SearchBox::listAllSectionId())->keyBy('id');
        if (! $sections->has($category->mode)) {
            throw new UploadValidationException(Locale::trans('upload.invalid_section', [], null), 'type');
        }
        $section = $sections->get($category->mode);
        if (! $section instanceof SearchBox) {
            throw new UploadValidationException(Locale::trans('upload.invalid_section', [], null), 'type');
        }
        if ($checkUploadPermission) {
            $this->canUploadToSection($request, $section);
        }

        $sectionResource = new SearchBoxResource($section);
        $sectionData = $sectionResource->response()->getData(true);
        /** @var array{categories?: array<int, array<string, mixed>>, sub_categories?: array<int, array<string, mixed>>, tags?: array<int, array<string, mixed>>} $sectionInfo */
        $sectionInfo = is_array($sectionData) && isset($sectionData['data']) && is_array($sectionData['data']) ? $sectionData['data'] : [];
        $categories = array_column($sectionInfo['categories'] ?? [], 'id');
        if (! in_array($category->id, $categories)) {
            throw new UploadValidationException(Locale::trans('upload.invalid_category', [], null), 'type');
        }
        /** @var array<string, array{data: array<int, array<string, mixed>>, label: string}> $subCategoryInfo */
        $subCategoryInfo = array_column($sectionInfo['sub_categories'] ?? [], null, 'field');
        $subCategories = [];
        foreach (SearchBox::$taxonomies as $name => $info) {
            $value = $this->getSubCategoryValue($request, (string) $name, $category->mode);
            if ($value > 0 && isset($subCategoryInfo[$name])) {
                $subCategoryValues = array_column($subCategoryInfo[$name]['data'], 'name', 'id');
                if (! isset($subCategoryValues[$value])) {
                    throw new UploadValidationException(Locale::trans('upload.invalid_sub_category_value', ['field' => $name, 'label' => $subCategoryInfo[$name]['label'], 'value' => $value], null), (string) $name.'_sel');
                }
            }
            $subCategories[$name] = $value > 0 && isset($subCategoryInfo[$name]) ? $value : 0;
        }

        $tags = $this->getTags($request, $category->mode);
        $allTags = array_column($sectionInfo['tags'] ?? [], 'name', 'id');
        foreach ($tags as $tag) {
            if (! isset($allTags[Cast::toInt($tag)])) {
                throw new UploadValidationException(Locale::trans('upload.invalid_tag', ['tag' => $tag], null), 'tags');
            }
        }

        return compact('subCategories', 'tags');
    }

    public function getCover(Request $request): string
    {
        $descr = Cast::toStr($request->input('descr', ''));
        if (empty($descr)) {
            return '';
        }
        $descriptionArr = Description::parse($descr);

        return Description::firstImageUrl($descriptionArr, '');
    }

    public function getPrice(Request $request): int
    {
        $price = $request->price ?: 0;
        if (! is_numeric($price)) {
            throw new UploadValidationException(Locale::trans('upload.invalid_price', ['price' => $price], null), 'price');
        }
        if ($price > 0) {
            if (! Permission::canSetTorrentPrice()) {
                throw new UploadValidationException(Locale::trans('upload.no_permission_to_set_torrent_price', [], null), 'price');
            }
            $siteConfig = SiteConfig::current();
            if (! $siteConfig->torrent->paidTorrentEnabled()) {
                throw new UploadValidationException(Locale::trans('upload.paid_torrent_not_enabled', [], null), 'price');
            }
            $maxPrice = $siteConfig->torrent->maxPrice();
            if ($maxPrice > 0 && $price > $maxPrice) {
                throw new UploadValidationException(Locale::trans('upload.price_too_much', [], null), 'price');
            }
        }

        return intval($price);
    }

    public function getHitAndRun(Request $request, Category $category): int
    {
        $hr = $request->input("hr.{$category->mode}");
        if (! is_numeric($hr)) {
            $hr = $request->input('hr', 0);
        }
        $hr = Cast::toInt($hr);
        if ($hr > 0 && ! Permission::canSetTorrentHitAndRun()) {
            throw new UploadValidationException(Locale::trans('upload.no_permission_to_set_torrent_hr', [], null), 'hr');
        }
        if (! in_array($hr, [0, 1])) {
            throw new UploadValidationException(Locale::trans('upload.invalid_hr', [], null), 'hr');
        }

        return intval($hr);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getPosStateInfo(Request $request): array
    {
        $posState = Cast::toStr($request->input('pos_state')) ?: TorrentPosState::NONE->value;
        $posStateUntilInput = Cast::toStr($request->input('pos_state_until'));
        $posStateUntil = $posStateUntilInput ?: null;
        if ($posState !== TorrentPosState::NONE->value) {
            if (! Permission::canSetTorrentPosState()) {
                throw new UploadValidationException('upload.no_permission_to_set_torrent_pos_state', 'pos_state');
            }
            if (! isset(Torrent::$posStates[$posState])) {
                throw new UploadValidationException(Locale::trans('upload.invalid_pos_state', ['pos_state' => $posState], null), 'pos_state');
            }
        }
        if ($posState == TorrentPosState::NONE->value) {
            $posStateUntil = null;
        }
        if ($posStateUntil && Carbon::parse($posStateUntil)->lt(Carbon::now())) {
            throw new UploadValidationException(Locale::trans('upload.invalid_pos_state_until', [], null), 'pos_state_until');
        }

        return compact('posState', 'posStateUntil');
    }

    public function getApprovalStatus(Request $request): int
    {
        if (Permission::canTorrentApprovalAllowAutomatic()) {
            return TorrentApprovalStatus::ALLOW->value;
        }

        return TorrentApprovalStatus::NONE->value;
    }

    private function canUploadToSection(Request $request, SearchBox $section): bool
    {
        $user = ActorContext::current()->user;
        if (! $user instanceof User) {
            throw new NexusException('Unauthenticated');
        }
        if (! $user->uploadpos) {
            throw new UploadValidationException(Locale::trans('upload.text_unauthorized_to_upload', [], null));
        }

        $uploadDenyApprovalDenyCount = SiteConfig::current()->main->uploadDenyApprovalDenyCount();
        $approvalDenyCount = $this->torrentRepository->countDeniedByOwner((int) $user->id);
        if ($uploadDenyApprovalDenyCount > 0 && $approvalDenyCount >= $uploadDenyApprovalDenyCount) {
            throw new UploadValidationException(Locale::trans('upload.approval_deny_reach_upper_limit', [], null));
        }

        if ($section->isSectionBrowse()) {
            $offerId = Cast::toInt($request->input('offer'));
            if ($offerId > 0 && SiteConfig::current()->main->showOffer() && $this->torrentUploadRepository->isAllowedOffer($offerId, $user->id)) {
                return true;
            }

            $offerSkipApprovedCount = SiteConfig::current()->main->offerSkipApprovedCount();
            if ($user->offer_allowed_count >= $offerSkipApprovedCount) {
                return true;
            }
            if (Time::isWeekendUploadOpen(Setting::getIsUploadOpenAtWeekend(), time())) {
                return true;
            }
            if (! Permission::canUploadToNormalSection()) {
                throw new UploadValidationException(Locale::trans('upload.unauthorized_upload_freely', [], null));
            }

            return true;
        }
        throw new UploadValidationException(Locale::trans('upload.invalid_section', [], null), 'type');
    }

    private function getSubCategoryValue(Request $request, string $name, int $mode): int
    {
        $legacyKey = "{$name}_sel.{$mode}";
        if ($request->has($legacyKey)) {
            $value = $request->input($legacyKey, 0);
        } else {
            $value = $request->get($name, 0);
        }

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @return array<int, mixed>
     */
    private function getTags(Request $request, int $mode): array
    {
        if ($request->has("tags.{$mode}")) {
            $tags = $request->input("tags.{$mode}", []);

            return is_array($tags) ? array_values($tags) : [];
        }

        $tagsRaw = $request->input('tags') ?: [];
        if (is_array($tagsRaw)) {
            return array_values($tagsRaw);
        }

        return explode(',', Cast::toStr($tagsRaw));
    }
}
