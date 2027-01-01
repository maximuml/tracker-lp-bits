<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\Enums\BusinessType;
use App\Models\Poll;
use App\Repositories\IndexRepository;
use App\Repositories\PollRepository;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use Illuminate\Support\Facades\DB;

/**
 * Records an index-poll vote — shared by the legacy POST /index
 * handler and the Livewire IndexPoll component.
 */
final class PollVoteService
{
    public function __construct(
        private readonly IndexRepository $indexRepository,
        private readonly BonusLedgerServiceInterface $ledger,
        private readonly ?NexusCache $cache = null,
    ) {}

    /**
     * @param  array<string, mixed>  $user
     */
    public function vote(array $user, int $choice): bool
    {
        // Allow 0-19 for normal options, 255 for blank vote.
        if ($choice < 0 || ($choice > Poll::MAX_OPTION_INDEX && $choice !== 255)) {
            return false;
        }

        $poll = $this->indexRepository->getCurrentPoll();
        if (! is_array($poll) || ! isset($poll['id']) || $user === []) {
            return false;
        }
        $user['id'] = Cast::toInt($user['id'] ?? null);

        $pollId = Cast::toInt($poll['id']);

        $optionKey = "option{$choice}";
        // Audit P2: strict presence check — "0" is a valid option text.
        $optionValue = $poll[$optionKey] ?? null;
        if ($choice !== 255 && ($optionValue === null || $optionValue === '')) {
            return false;
        }

        if ($this->indexRepository->hasVoted($pollId, $user['id'])) {
            return false;
        }

        // Audit R1: the vote insert and the bonus commit in one
        // transaction — a failure between the two used to strand one half.
        // A concurrent duplicate still loses the unique-key race inside
        // recordPollVote; only the winning insert reaches the award.
        $pollvoteBonus = SiteConfig::current()->bonus->pollVote();
        $recorded = DB::transaction(function () use ($pollId, $user, $choice, $pollvoteBonus) {
            if (! $this->indexRepository->recordPollVote($pollId, $user['id'], $choice)) {
                return false;
            }
            $this->ledger->award((int) $user['id'], (float) $pollvoteBonus, BusinessType::POLL_VOTE, 'Poll vote');

            return true;
        });
        if (! $recorded) {
            return false;
        }

        $this->cache?->forget('current_poll_content');
        PollRepository::clearPollResultCaches($pollId);

        return true;
    }
}
