<?php

declare(strict_types=1);

namespace App\Services\Announce;

use App\Contracts\PeerLimitGuardInterface;
use App\DTOs\Announce\AnnounceUser;
use App\DTOs\AnnounceRequestDto;
use App\Enums\UserClass as UserClassEnum;
use App\Exceptions\TrackerException;
use App\Exceptions\TrackerWarningException;
use App\Models\Peer;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Format;
use App\Support\Url;

/**
 * Wait-time and simultaneous-leech slot policy for new peers, plus the
 * announce "warning" response used to report them. Extracted from
 * PeerLifecycle to keep both classes under the 400-line ratchet.
 */
final class PeerLimitGuard implements PeerLimitGuardInterface
{
    /**
     * @param  array<string, mixed>  $torrent
     */
    public function __construct(
        private readonly AnnounceRequestDto $dto,
        private readonly array $torrent,
    ) {}

    public function enforceForNewPeer(AnnounceUser $user): void
    {
        if ($user->classAtLeast((int) UserClassEnum::VIP->value)) {
            return;
        }

        $ratio = ($user->downloaded > 0) ? ($user->uploaded / $user->downloaded) : 1;
        $gigs = $user->downloaded / (1024 * 1024 * 1024);

        if ($gigs <= 10) {
            return;
        }

        if (SiteConfig::current()->main->waitSystem()) {
            $elapsed = TIMENOW - Cast::toInt($this->torrent['ts'] ?? null);
            // Wait window in hours; $elapsed is in seconds.
            $wait = match (true) {
                $ratio < 0.4 => 24,
                $ratio < 0.5 => 12,
                $ratio < 0.6 => 6,
                $ratio < 0.8 => 3,
                default => 0,
            };

            $remaining = $wait * 3600 - $elapsed;
            if ($remaining > 0) {
                $faqUrl = Url::schemeAndHost(true).'/web/faq#id46';
                $this->warn(
                    'Your ratio is too low! You need to wait '.Format::prettyTimeWithLocale($remaining).' to start, please read '.$faqUrl.' for details',
                    $remaining
                );
            }
        }

        if (SiteConfig::current()->main->maxDlSystem()) {
            $max = match (true) {
                $ratio < 0.5 => 1,
                $ratio < 0.65 => 2,
                $ratio < 0.8 => 3,
                $ratio < 0.95 => 4,
                default => 0,
            };

            if ($max > 0) {
                $leechingCount = Peer::query()
                    ->where('userid', $user->id)
                    ->where('seeder', 0)
                    ->count();

                if ($leechingCount >= $max) {
                    throw TrackerException::failure(
                        "Your slot limit is reached! You may at most download $max torrents at the same time, please read ".Url::schemeAndHost(true).'/web/faq#id66 for details'
                    );
                }
            }
        }
    }

    public function warn(string $message, int $interval = 7200): void
    {
        if ($this->dto->event !== null && in_array($this->dto->event, ['completed', 'stopped'], true)) {
            throw TrackerException::failure($message);
        }

        $torrentValues = $this->torrent;
        /** @var array{seeders: int|string, leechers: int|string, times_completed: int|string, ...} $torrentValues */
        $base = [
            'interval' => MIN_ANNOUNCE_WAIT_SECOND,
            'min interval' => MIN_ANNOUNCE_WAIT_SECOND,
            'complete' => (int) ($torrentValues['seeders'] ?? 0),
            'incomplete' => (int) ($torrentValues['leechers'] ?? 0),
            'downloaded' => (int) ($torrentValues['times_completed'] ?? 0),
            'peers' => $this->dto->compact ? '' : [],
        ];
        if ($this->dto->compact) {
            $base['peers6'] = '';
        }

        throw new TrackerWarningException($message, $base, $interval);
    }
}
