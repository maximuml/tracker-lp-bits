<?php

declare(strict_types=1);

namespace App\Services\Announce;

use App\DTOs\AnnounceRequestDto;
use App\Exceptions\TrackerException;
use App\Exceptions\TrackerWarningException;
use App\Services\PasskeyUserLookup;
use App\Support\RedisGuard;
use Illuminate\Support\Facades\Redis;

/**
 * Announce rate limiting / deduplication checks.
 *
 * Implements the Redis-backed locks previously found in
 * `AnnounceService::rateLimitLocks()`:
 *   - passkey_invalid cache check
 *   - isReAnnounce (deduplication of concurrent announces)
 *   - torrent_not_exists cache check
 *   - reAnnounceCheckByInfoHash frequency gate
 */
final class RateLimiter
{
    private const RE_ANNOUNCE_INTERVAL = 5;

    private const FREQUENCY_INTERVAL = 30;

    public function check(AnnounceRequestDto $dto): RateLimitResult
    {
        // Fail open when Redis is down: rate limiting and dedup are
        // best-effort — announce must keep serving from the database.
        if (! RedisGuard::available()) {
            return new RateLimitResult(false);
        }

        /** @var \Redis|null $redis */
        $redis = RedisGuard::attempt(static fn () => Redis::connection()->client());
        if ($redis === null) {
            return new RateLimitResult(false);
        }

        $passkey = $dto->passkey->toString();
        $infoHashBinary = $dto->infoHash->toBinary();
        $infoHashFingerprint = $dto->infoHash->fingerprint();

        if (RedisGuard::attempt(static fn () => $redis->get(PasskeyUserLookup::invalidKey($passkey)))) {
            $this->warn($dto, 'Passkey invalid');
        }

        // The event is part of the dedup key: a stopped/completed announce
        // right after a started one is a state transition, not a duplicate —
        // without it the early return skips PeerLifecycle (ghost peer rows
        // and lost accounting). Only same-event retries inside the window
        // are deduplicated.
        $lockParams = ['info_hash' => $infoHashBinary, 'passkey' => $passkey, 'event' => (string) $dto->event];
        $reAnnounceKey = 'isReAnnounce:'.hash('xxh128', http_build_query($lockParams));
        // RedisGuard::attempt returns null when Redis is down — treating
        // that as a re-announce would skip peer registration and traffic
        // accounting for every first announce during the outage.
        $reAnnounceSet = RedisGuard::attempt(static fn () => $redis->set($reAnnounceKey, TIMENOW, ['nx', 'ex' => self::RE_ANNOUNCE_INTERVAL]));
        $isReAnnounce = $reAnnounceSet !== null && ! $reAnnounceSet;

        // A stopped/completed announce ends the session: clear the sibling
        // dedup keys so a subsequent started (client restart within the 5 s
        // window) is a new session, not a duplicate of the earlier started.
        if ($dto->isStoppedOrCompleted()) {
            foreach (['', 'started', 'stopped', 'completed', 'paused'] as $otherEvent) {
                if ($otherEvent === (string) $dto->event) {
                    continue;
                }
                $otherKey = 'isReAnnounce:'.hash('xxh128', http_build_query(
                    ['info_hash' => $infoHashBinary, 'passkey' => $passkey, 'event' => $otherEvent]
                ));
                RedisGuard::attempt(static fn () => $redis->del($otherKey));
            }
        }

        if (RedisGuard::attempt(static fn () => $redis->get("torrent_not_exists:{$infoHashBinary}"))) {
            throw TrackerException::failure('torrent not registered with this tracker');
        }

        $frequencyKey = "reAnnounceCheckByInfoHash:{$passkey}:{$infoHashFingerprint}";
        $isStoppedOrCompleted = $dto->isStoppedOrCompleted();

        if (
            ! $isStoppedOrCompleted
            && ! $isReAnnounce
            && ! RedisGuard::attempt(static fn () => $redis->set($frequencyKey, TIMENOW, ['nx', 'ex' => self::FREQUENCY_INTERVAL]))
        ) {
            $this->warn($dto, 'Request too frequent(h)', 300);
        }

        return new RateLimitResult($isReAnnounce);
    }

    private function warn(AnnounceRequestDto $dto, string $message, int $interval = 7200): void
    {
        if ($dto->isStoppedOrCompleted()) {
            throw TrackerException::failure($message);
        }

        throw new TrackerWarningException($message, $this->emptyBase($dto), $interval);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyBase(AnnounceRequestDto $dto): array
    {
        $base = [
            'interval' => MIN_ANNOUNCE_WAIT_SECOND,
            'min interval' => MIN_ANNOUNCE_WAIT_SECOND,
            'complete' => 0,
            'incomplete' => 0,
            'downloaded' => 0,
            'peers' => $dto->compact ? '' : [],
        ];

        if ($dto->compact) {
            $base['peers6'] = '';
        }

        return $base;
    }
}
