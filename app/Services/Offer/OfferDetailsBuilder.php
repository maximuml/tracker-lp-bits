<?php

declare(strict_types=1);

namespace App\Services\Offer;

use App\Auth\Permission;
use App\Contracts\Repositories\OfferCommentRepositoryInterface;
use App\Contracts\Repositories\OfferRepositoryInterface;
use App\Contracts\Repositories\OfferVoteRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\OfferAllowed;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UserTimeType;
use App\Support\Cache\NexusCache;
use App\Support\Format;
use App\Support\Html\SafeHtml;
use App\Support\PageResponses;
use App\Support\Pagination;
use App\Support\Time;
use App\Support\UserDisplay;
use App\ViewModels\Offer\OfferAllowedBadge;
use App\ViewModels\Offer\OfferDetailsViewModel;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Builds the single-offer details section (badges, votes, pager, descr).
 */
final class OfferDetailsBuilder
{
    public function __construct(
        private readonly OfferRepositoryInterface $offerRepository,
        private readonly OfferVoteRepositoryInterface $offerVoteRepository,
        private readonly OfferCommentRepositoryInterface $offerCommentRepository,
        private readonly NexusCache $cache,
    ) {}

    public function build(ActorContext $actor, int $userId, Request $request): OfferDetailsViewModel
    {
        $id = (int) $request->query('id', 0);
        if (! $id) {
            throw ValidationException::withMessages(['id' => __('offers.std_smell_rat')]);
        }

        $offer = $this->offerRepository->findOffer($id);
        if (! $offer) {
            PageResponses::abort(__('offers.std_error'), __('offers.text_nothing_found'));
        }
        $offerState = $offer->allowed ?? OfferAllowed::PENDING;
        $offerUserid = (int) ($offer->userid ?? 0);

        $timeFormat = Time::formatHtml($offer->added?->format('Y-m-d H:i:s'), true, false);
        $offertime = SafeHtml::fromPlainText(
            ($actor->value('timetype', 1)) !== UserTimeType::TIMEALIVE->value
                ? __('offers.text_at')
                : __('offers.text_blank')
        )->append($timeFormat);

        $status = match ($offerState) {
            OfferAllowed::PENDING => new OfferAllowedBadge(__('offers.text_pending'), 'nx-color-red', 'pending'),
            OfferAllowed::ALLOWED => new OfferAllowedBadge(__('offers.text_allowed'), 'nx-color-green', 'allowed'),
            default => new OfferAllowedBadge(__('offers.text_denied'), 'nx-color-red', 'denied'),
        };

        $voteCounts = $this->offerVoteRepository->getVoteCounts($id);
        $yeah = (int) $voteCounts['yeah'];
        $against = (int) $voteCounts['against'];

        $isPending = $offerState === OfferAllowed::PENDING;
        $allowed = $offerState === OfferAllowed::ALLOWED;

        $allowedNote = '';
        if ($allowed && $userId !== $offerUserid) {
            $allowedNote = __('offers.text_voter_receives_pm_note');
        }
        if ($allowed && $userId === $offerUserid) {
            $allowedNote = __('offers.text_urge_upload_offer_note');
        }

        $description = SafeHtml::fromPlainText('');
        if (! empty($offer->descr)) {
            $descrKey = 'fmt_offer_'.md5((string) $offer->descr);
            $cachedDescr = $this->cache->get($descrKey);
            if (is_string($cachedDescr)) {
                $description = SafeHtml::fromRenderedContent($cachedDescr);
            } else {
                $description = Format::formatComment((string) $offer->descr);
                $this->cache->put($descrKey, (string) $description, 86400);
            }
        }

        // Comments section
        $commentCount = $this->offerCommentRepository->countComments($id);

        $pagerTop = SafeHtml::fromPlainText('');
        $pagerBottom = SafeHtml::fromPlainText('');
        $pager = [];
        if ($commentCount) {
            [$pagerTop, $pagerBottom, , , , , $pager] = Pagination::pager(10, $commentCount, "/web/offers?id={$id}&off_details=1&", ['lastpagedefault' => 1]);
        }

        return new OfferDetailsViewModel(
            id: $id,
            name: (string) ($offer->name ?? ''),
            offeredBy: UserDisplay::username($offerUserid),
            offerTime: $offertime,
            status: $status,
            showAllowRow: Permission::can(PermissionEnum::OFFER_MANAGE) && $isPending,
            isPending: $isPending,
            canAgainst: Permission::can(PermissionEnum::AGAINST_OFFER),
            yeah: $yeah,
            against: $against,
            allowedNote: $allowedNote,
            showEditDelete: $userId === $offerUserid || Permission::can(PermissionEnum::OFFER_MANAGE),
            description: $description,
            commentCount: $commentCount,
            pagerTop: $pagerTop,
            pagerBottom: $pagerBottom,
            pager: $pager,
        );
    }
}
