<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\PeerLimitGuardInterface;
use App\DTOs\Announce\AnnounceUser;
use App\Exceptions\TrackerWarningException;

/**
 * Recording peer-limit double for PeerLifecycle boundary tests. Detailed
 * wait/slot policy remains covered by PeerLimitGuardTest.
 */
final class FakePeerLimitGuard implements PeerLimitGuardInterface
{
    /** @var list<int> */
    private array $enforceCalls = [];

    /** @var list<array{message: string, interval: int}> */
    private array $warnCalls = [];

    public function enforceForNewPeer(AnnounceUser $user): void
    {
        $this->enforceCalls[] = $user->id;
    }

    public function warn(string $message, int $interval = 7200): void
    {
        $this->warnCalls[] = ['message' => $message, 'interval' => $interval];

        throw new TrackerWarningException($message, [], $interval);
    }

    /** @return list<int> */
    public function enforceCalls(): array
    {
        return $this->enforceCalls;
    }

    /** @return list<array{message: string, interval: int}> */
    public function warnCalls(): array
    {
        return $this->warnCalls;
    }
}
