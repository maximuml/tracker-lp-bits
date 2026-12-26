<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\BusinessType;
use App\Models\User;

interface BonusLedgerServiceInterface
{
    /** @param  array<string, mixed>  $userUpdates */
    public function debit(User|int $user, float $amount, BusinessType $type, string $comment = '', array $userUpdates = []): void;

    public function credit(int $userId, float $amount, BusinessType $type, string $comment = ''): void;

    public function award(int $userId, float $amount, BusinessType $type, string $comment = '', ?string $bonusTweak = null): void;

    public function revoke(int $userId, float $amount, BusinessType $type, string $comment = '', ?string $bonusTweak = null): void;

    public function transfer(
        int $fromUserId,
        int $toUserId,
        float $debitAmount,
        BusinessType $debitType,
        BusinessType $creditType,
        ?float $creditAmount = null,
        string $debitComment = '',
        string $creditComment = '',
    ): void;
}
