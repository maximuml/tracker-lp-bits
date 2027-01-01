<?php

declare(strict_types=1);

namespace App\Services\Offer;

use App\Contracts\Repositories\OfferRepositoryInterface;
use App\Contracts\Repositories\OfferVoteRepositoryInterface;
use App\Enums\OfferVote;
use App\Support\Cast;
use App\Support\Pagination;
use App\Support\RequestValues;
use App\Support\UserDisplay;
use Illuminate\Http\Request;

/**
 * Builds the offer vote listing (who voted what on one offer).
 */
final class OfferVoteListBuilder
{
    public function __construct(
        private readonly OfferRepositoryInterface $offerRepository,
        private readonly OfferVoteRepositoryInterface $offerVoteRepository,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Request $request): array
    {
        $offerId = (int) $request->query('id', 0);
        $count = $this->offerVoteRepository->getVoteCount($offerId);
        $offerName = (string) $this->offerRepository->getOfferName($offerId);

        $perpage = 25;
        $self = RequestValues::serverValue('PHP_SELF');
        [$pagerTop, $pagerBottom, , $offset, $perpage, , $pager] = Pagination::pager($perpage, $count, $self.'?id='.$offerId.'&offer_vote=1&');
        $voteRows = $this->offerVoteRepository->getVoteRows($offerId, Cast::toInt($offset), Cast::toInt($perpage));

        UserDisplay::preload($voteRows->map(fn ($r) => Cast::toInt(((array) $r)['userid'] ?? null))->all());
        $rows = [];
        foreach ($voteRows as $arr) {
            $arrArr = (array) $arr;
            $rows[] = [
                'username' => UserDisplay::username(Cast::toInt($arrArr['userid'] ?? null)),
                'vote' => OfferVote::tryFrom(Cast::toInt($arrArr['vote'] ?? null))?->stringValue() ?? 'unknown',
            ];
        }

        return [
            'offerId' => $offerId,
            // Audit5 N33: escaped at output, not here.
            'offerName' => $offerName,
            'hasVotes' => ! $voteRows->isEmpty(),
            'noVotesNote' => __('offers.std_no_votes_yet'),
            'pagerTop' => $pagerTop,
            'pagerBottom' => $pagerBottom,
            'pager' => $pager,
            'rows' => $rows,
        ];
    }
}
