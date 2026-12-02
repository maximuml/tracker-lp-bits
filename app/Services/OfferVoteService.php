<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\Contracts\Repositories\OfferRepositoryInterface;
use App\Contracts\Repositories\OfferVoteRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\BusinessType;
use App\Enums\OfferAllowed;
use App\Enums\Permission\PermissionEnum;
use App\Repositories\MessageRepository;
use App\Support\Config\SiteConfig;
use App\Support\Locale;
use App\Support\Log;
use App\Support\PageResponses;
use App\Support\RequestValues;
use App\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use LogicException;

/**
 * Handles offer voting (?id=N&vote=yeah|against) — ported from the legacy
 * offers.php flow: guards (against-permission, owner, duplicate), vote
 * increment, allow/deny thresholds with PM notification, vote record and
 * bonus points.
 */
final class OfferVoteService
{
    public function __construct(
        private readonly ActorContext $actor,
        private readonly OfferRepositoryInterface $offerRepository,
        private readonly OfferVoteRepositoryInterface $offerVoteRepository,
        private readonly MessageRepository $messageRepository,
        private readonly BonusLedgerServiceInterface $ledger,
    ) {}

    public function handleVote(Request $request): ?Response
    {
        $vote = $request->string('vote')->toString();
        if ($vote === '') {
            return null;
        }

        $offerid = $request->integer('id');
        $this->castVote($offerid, $vote);

        return response(
            view('offers.vote-accepted', ['url' => "/web/offers?id={$offerid}&off_details=1"])->render()
        );
    }

    /**
     * Guards + mutation shared by the legacy POST handler and the
     * OfferVote Livewire component. Throws HttpResponseException via
     * abort() on every guard failure — callers needing inline errors
     * must pre-check the same conditions or catch it.
     */
    public function castVote(int $offerid, string $vote): void
    {
        if ($vote === 'against' && ! $this->actor->can(PermissionEnum::AGAINST_OFFER)) {
            $this->abort(__('offers.std_error'), __('offers.std_smell_rat'));
        }
        if ($vote !== 'yeah' && $vote !== 'against') {
            $this->abort(__('offers.std_error'), __('offers.std_smell_rat'));
        }

        $userid = $this->actor->id;

        if ($this->offerRepository->getOfferOwner($offerid) === $userid) {
            $this->abort(__('offers.std_error'), __('offers.std_cannot_vote_youself'));
        }
        if ($this->offerVoteRepository->userVoted($offerid, $userid)) {
            $this->abort(__('offers.std_already_voted'), view('components.offers.back_to_details', ['note' => __('offers.std_already_voted_note'), 'url' => "/web/offers?id={$offerid}&off_details=1"])->render(), false);
        }

        $offer = $this->offerRepository->findOfferWithUser($offerid);
        if ($offer === null) {
            $this->abort(__('offers.std_error'), __('offers.text_nothing_found'));
            throw new LogicException('Expected non-null offer.');
        }

        if (! $this->offerVoteRepository->recordVote($offerid, $userid, $vote)) {
            $this->abort(__('offers.std_already_voted'), view('components.offers.back_to_details', ['note' => __('offers.std_already_voted_note'), 'url' => "/web/offers?id={$offerid}&off_details=1"])->render(), false);
        }

        $this->offerVoteRepository->incrementVote($offerid, $vote);
        $locale = Locale::userLocale((int) $offer->userid);

        $offerVotes = $this->offerRepository->findOfferWithVotes($offerid);
        if ($offerVotes === null) {
            throw new LogicException('Expected non-null offer.');
        }
        $yeah = (int) $offerVotes->yeah;
        $against = (int) $offerVotes->against;
        $minoffervotes = SiteConfig::current()->main->minOfferVotes();
        $offeruptimeout = SiteConfig::current()->main->offerUploadTimeout(0);
        $offervoteBonus = SiteConfig::current()->bonus->offerVote();
        $finishtime = date('Y-m-d H:i:s');
        $url = Url::absolute($this->baseUrl())."/web/offers?id={$offerid}&off_details=1";

        if (($yeah - $against) >= $minoffervotes && $offerVotes->allowed !== OfferAllowed::ALLOWED) {
            if ($offeruptimeout) {
                $timeouthour = (int) floor($offeruptimeout / 3600);
                $timeoutnote = Locale::trans('offer.msg_you_must_upload_in', [], $locale).$timeouthour.Locale::trans('offer.msg_hours_otherwise', [], $locale);
            } else {
                $timeoutnote = '';
            }
            $this->offerRepository->allowOffer($offerid, $finishtime);
            $this->messageRepository->add([
                'sender' => null,
                'subject' => Locale::trans('offer.msg_your_offer_allowed', [], $locale),
                'receiver' => (int) $offerVotes->userid,
                'added' => $finishtime,
                'msg' => Locale::trans('offer.msg_offer_voted_on', [], $locale)."[b][url={$url}]".$offerVotes->name.'[/url][/b].'.Locale::trans('offer.msg_find_offer_option', [], $locale).$timeoutnote,
            ]);
            Log::writeWithContext("System allowed offer {$offerVotes->name}", 'normal');
        }
        if (($against - $yeah) >= $minoffervotes && $offerVotes->allowed !== OfferAllowed::DENIED) {
            $this->offerRepository->denyOffer($offerid);
            $this->messageRepository->add([
                'sender' => null,
                'subject' => Locale::trans('offer.msg_offer_deleted', [], $locale),
                'receiver' => (int) $offerVotes->userid,
                'added' => $finishtime,
                'msg' => Locale::trans('offer.msg_offer_voted_off', [], $locale)."[b][url={$url}]".$offerVotes->name.'[/url][/b].'.Locale::trans('offer.msg_offer_deleted', [], $locale),
            ]);
            Log::writeWithContext("System denied offer {$offerVotes->name}", 'normal');
        }

        $this->ledger->award($userid, (float) $offervoteBonus, BusinessType::OFFER_VOTE, 'Offer vote');
    }

    private function baseUrl(): string
    {
        return SiteConfig::current()->basic->baseUrl() ?: RequestValues::serverValue('HTTP_HOST', 'localhost');
    }

    private function abort(string $heading, string $text, bool $htmlstrip = true): void
    {
        PageResponses::abort($heading, $text, $htmlstrip);
    }
}
