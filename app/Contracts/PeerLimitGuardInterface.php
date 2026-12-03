<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Announce\AnnounceUser;

interface PeerLimitGuardInterface
{
    public function enforceForNewPeer(AnnounceUser $user): void;

    public function warn(string $message, int $interval = 7200): void;
}
