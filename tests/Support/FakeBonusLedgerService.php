<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\BonusLedgerServiceInterface;
use App\Enums\BusinessType;
use App\Models\BonusLogs;
use App\Models\User;
use App\Repositories\BonusConsumptionRepository;
use App\Support\Cache;
use App\Support\Config\SiteConfig;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * DB-backed ledger double for consumer integration tests.
 *
 * It preserves the observable balance/log contract without executing the
 * production ledger service, keeping mutation line coverage concentrated in
 * BonusLedgerServiceTest.
 */
final class FakeBonusLedgerService implements BonusLedgerServiceInterface
{
    /** @var list<array{method: string, args: array<int|string, mixed>}> */
    private array $calls = [];

    /** @param  array<string, mixed>  $userUpdates */
    public function debit(User|int $user, float $amount, BusinessType $type, string $comment = '', array $userUpdates = []): void
    {
        $this->record('debit', [$user instanceof User ? $user->id : $user, $amount, $type->value, $comment]);
        app(BonusConsumptionRepository::class)->consumeUserBonus($user, $amount, $type->value, $comment, $userUpdates);
    }

    public function credit(int $userId, float $amount, BusinessType $type, string $comment = ''): void
    {
        $this->record('credit', [$userId, $amount, $type->value, $comment]);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Credit amount must be positive.');
        }
        $this->applyDelta($userId, Decimal::of($amount), $type, $comment, strict: true);
    }

    public function award(int $userId, float $amount, BusinessType $type, string $comment = '', ?string $bonusTweak = null): void
    {
        $this->record('award', [$userId, $amount, $type->value, $comment]);
        if ($amount <= 0 || ! $this->bonusPointsActive($bonusTweak)) {
            return;
        }
        $this->applyDelta($userId, Decimal::of($amount), $type, $comment, strict: false);
    }

    public function revoke(int $userId, float $amount, BusinessType $type, string $comment = '', ?string $bonusTweak = null): void
    {
        $this->record('revoke', [$userId, $amount, $type->value, $comment]);
        if ($amount <= 0 || ! $this->bonusPointsActive($bonusTweak)) {
            return;
        }
        $this->applyDelta($userId, Decimal::of(-$amount), $type, $comment, strict: false);
    }

    public function transfer(
        int $fromUserId,
        int $toUserId,
        float $debitAmount,
        BusinessType $debitType,
        BusinessType $creditType,
        ?float $creditAmount = null,
        string $debitComment = '',
        string $creditComment = '',
    ): void {
        $this->record('transfer', [$fromUserId, $toUserId, $debitAmount, $debitType->value, $creditType->value, $creditAmount]);
        if ($fromUserId === $toUserId) {
            throw new \LogicException('Cannot transfer bonus to yourself.');
        }
        $creditAmount ??= $debitAmount;

        DB::transaction(function () use ($fromUserId, $toUserId, $debitAmount, $creditAmount, $debitType, $creditType, $debitComment, $creditComment) {
            $locked = DB::table('users')
                ->whereIn('id', [$fromUserId, $toUserId])
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();
            if (! in_array($fromUserId, $locked, true)) {
                throw new \LogicException('Sender not found.');
            }
            if (! in_array($toUserId, $locked, true)) {
                throw new \LogicException('Recipient not found.');
            }

            $this->debit($fromUserId, $debitAmount, $debitType, $debitComment);
            $this->credit($toUserId, $creditAmount, $creditType, $creditComment);
        });
    }

    /** @return list<array{method: string, args: array<int|string, mixed>}> */
    public function calls(): array
    {
        return $this->calls;
    }

    /** @param  numeric-string  $delta */
    private function applyDelta(int $userId, string $delta, BusinessType $type, string $comment, bool $strict): void
    {
        DB::transaction(function () use ($userId, $delta, $type, $comment, $strict) {
            $lockedUser = DB::table('users')
                ->where('id', $userId)
                ->lockForUpdate()
                ->first(['id', 'seedbonus', 'passkey']);
            if ($lockedUser === null) {
                if ($strict) {
                    throw new \InvalidArgumentException('User not found');
                }

                return;
            }

            $oldUserBonus = (float) ($lockedUser->seedbonus ?? 0);
            $newUserBonus = bcadd(Decimal::of($oldUserBonus), $delta, 10);
            $affectedRows = DB::table('users')
                ->where('id', $userId)
                ->where('seedbonus', $oldUserBonus)
                ->update(['seedbonus' => $newUserBonus]);
            if ($affectedRows != 1) {
                throw new \RuntimeException('Update user seedbonus fail.');
            }
            $nowStr = now()->toDateTimeString();
            BonusLogs::query()->insert([
                'business_type' => $type->value,
                'uid' => $userId,
                'old_total_value' => $oldUserBonus,
                'value' => abs((float) $delta),
                'new_total_value' => $newUserBonus,
                'comment' => sprintf('[%s] %s', $type->label(), $comment),
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ]);
            Cache::clearUser($userId, (string) ($lockedUser->passkey ?? ''));
        });
    }

    private function bonusPointsActive(?string $bonusTweak): bool
    {
        $bonusTweak ??= SiteConfig::current()->tweak->bonus();

        return $bonusTweak === 'enable' || $bonusTweak === 'disablesave';
    }

    /** @param  array<int|string, mixed>  $args */
    private function record(string $method, array $args): void
    {
        $this->calls[] = ['method' => $method, 'args' => $args];
    }
}
