<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\Enums\BusinessType;
use App\Enums\HitAndRunMode;
use App\Enums\HitAndRunStatus;
use App\Exceptions\NexusException;
use App\Models\BonusLogs;
use App\Models\HitAndRun;
use App\Models\Torrent;
use App\Models\TorrentBuyLog;
use App\Models\User;
use App\Services\BonusPurchaseService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Attributes\TestCategory;
use Tests\Support\FakeBonusLedgerService;
use Tests\TestCase;

/**
 * B-04: TOCTOU guards on bonus-consuming purchases.
 *
 * consumeToCancelHitAndRun() must not charge twice for the same H&R and
 * consumeToBuyTorrent() must not sell the same torrent twice — the
 * status/duplicate checks now run inside the transaction under locks.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class BonusPurchaseServiceTest extends TestCase
{
    use DatabaseTransactions;

    private BonusPurchaseService $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BonusLedgerServiceInterface::class, new FakeBonusLedgerService);
        $this->repository = app(BonusPurchaseService::class);
        Settings::saveBatch('hr', ['mode' => HitAndRunMode::GLOBAL->value]);
        Settings::resetCache();
    }

    public function test_consume_to_cancel_hit_and_run_marks_pardoned_once(): void
    {
        $user = User::factory()->create(['seedbonus' => 10000.0]);
        $hitAndRun = HitAndRun::factory()->create([
            'uid' => $user->id,
            'status' => HitAndRunStatus::INSPECTING->value,
        ]);

        $result = $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);

        $this->assertTrue($result);
        $this->assertSame(
            HitAndRunStatus::PARDONED->value,
            HitAndRun::query()->where('id', $hitAndRun->id)->value('status')
        );
        // The pardon is a purchase: the cancel price must actually leave
        // the user's balance and land in bonus_logs — a regression that
        // drops the consumeUserBonus call hands out free pardons.
        $price = BonusLogs::getBonusForCancelHitAndRun();
        $this->assertSame(
            round(10000.0 - $price, 1),
            round((float) DB::table('users')->where('id', $user->id)->value('seedbonus'), 1)
        );
        $this->assertSame(1, DB::table('bonus_logs')
            ->where('uid', $user->id)
            ->where('business_type', BusinessType::CANCEL_HIT_AND_RUN->value)
            ->count());
    }

    public function test_consume_to_cancel_hit_and_run_throws_when_hr_disabled(): void
    {
        Settings::saveBatch('hr', ['mode' => HitAndRunMode::DISABLED->value]);
        Settings::resetCache();
        $user = User::factory()->create(['seedbonus' => 10000.0]);
        $hitAndRun = HitAndRun::factory()->create([
            'uid' => $user->id,
            'status' => HitAndRunStatus::INSPECTING->value,
        ]);

        try {
            $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);
            $this->fail('Expected ValidationException when H&R is disabled');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not enabled', (string) json_encode($e->errors()));
            $this->assertSame(10000.0, (float) DB::table('users')->where('id', $user->id)->value('seedbonus'));
        }
    }

    /**
     * B-04: a second call (the replayed request / the losing side of the
     * race) must throw instead of consuming bonus a second time.
     */
    public function test_consume_to_cancel_hit_and_run_rejects_repeat(): void
    {
        $user = User::factory()->create(['seedbonus' => 10000.0]);
        $hitAndRun = HitAndRun::factory()->create([
            'uid' => $user->id,
            'status' => HitAndRunStatus::INSPECTING->value,
        ]);

        $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);
        $bonusAfterFirst = (float) DB::table('users')->where('id', $user->id)->value('seedbonus');

        $this->expectException(ValidationException::class);
        try {
            $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);
        } finally {
            $this->assertSame(
                $bonusAfterFirst,
                (float) DB::table('users')->where('id', $user->id)->value('seedbonus')
            );
        }
    }

    /**
     * Production bug: cancelling a completed (REACHED) H&R charged the user
     * for nothing, and every domain failure surfaced as a 500 because
     * LogicException is not user-facing. Only INSPECTING/UNREACHED — the
     * same set staff pardon accepts — may be cancelled, and rejections
     * must be ValidationException (422), never LogicException.
     */
    public function test_consume_to_cancel_hit_and_run_rejects_reached_without_charge(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['seedbonus' => 10000.0]);
        $hitAndRun = HitAndRun::factory()->create([
            'uid' => $user->id,
            'status' => HitAndRunStatus::REACHED->value,
        ]);

        try {
            $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);
            $this->fail('Expected ValidationException for completed H&R');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('can not be cancelled', (string) json_encode($e->errors()));
        }
        $this->assertSame(10000.0, (float) DB::table('users')->where('id', $user->id)->value('seedbonus'));
        $this->assertSame(
            HitAndRunStatus::REACHED->value,
            HitAndRun::query()->where('id', $hitAndRun->id)->value('status')
        );
    }

    public function test_consume_to_cancel_hit_and_run_allows_unreached(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['seedbonus' => 10000.0]);
        $hitAndRun = HitAndRun::factory()->create([
            'uid' => $user->id,
            'status' => HitAndRunStatus::UNREACHED->value,
        ]);

        $this->assertTrue($this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id));
        $this->assertSame(
            HitAndRunStatus::PARDONED->value,
            HitAndRun::query()->where('id', $hitAndRun->id)->value('status')
        );
    }

    public function test_consume_to_cancel_hit_and_run_insufficient_bonus_is_user_facing(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['seedbonus' => 0.0]);
        $hitAndRun = HitAndRun::factory()->create([
            'uid' => $user->id,
            'status' => HitAndRunStatus::INSPECTING->value,
        ]);

        try {
            $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);
            $this->fail('Expected ValidationException for insufficient bonus');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not enough', (string) json_encode($e->errors()));
        }
        $this->assertSame(
            HitAndRunStatus::INSPECTING->value,
            HitAndRun::query()->where('id', $hitAndRun->id)->value('status')
        );
    }

    public function test_consume_to_cancel_hit_and_run_rejects_other_users_row(): void
    {
        $user = User::factory()->create(['seedbonus' => 10000.0]);
        $other = User::factory()->create();
        $hitAndRun = HitAndRun::factory()->create(['uid' => $other->id]);

        $this->expectException(ValidationException::class);
        $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);
    }

    /**
     * B-04: the duplicate-buy check lives inside the transaction — a
     * second call always throws and never double-charges.
     */
    public function test_consume_to_buy_torrent_rejects_duplicate_purchase(): void
    {
        $owner = User::factory()->create();
        $torrent = Torrent::factory()->create(['owner' => $owner->id, 'price' => 100]);
        $buyer = User::factory()->create(['seedbonus' => 10000.0]);

        $buyLog = $this->repository->consumeToBuyTorrent($buyer->id, $torrent->id);

        $this->assertNotNull($buyLog);
        $this->assertSame(1, TorrentBuyLog::query()
            ->where('uid', $buyer->id)
            ->where('torrent_id', $torrent->id)
            ->count());
        $bonusAfterFirst = (float) DB::table('users')->where('id', $buyer->id)->value('seedbonus');

        try {
            $this->repository->consumeToBuyTorrent($buyer->id, $torrent->id);
            $this->fail('Expected NexusException for duplicate purchase');
        } catch (NexusException) {
            $this->assertSame(1, TorrentBuyLog::query()
                ->where('uid', $buyer->id)
                ->where('torrent_id', $torrent->id)
                ->count());
            $this->assertSame(
                $bonusAfterFirst,
                (float) DB::table('users')->where('id', $buyer->id)->value('seedbonus')
            );
        }
    }

    public function test_consume_to_buy_torrent_allows_different_buyers(): void
    {
        $owner = User::factory()->create();
        $torrent = Torrent::factory()->create(['owner' => $owner->id, 'price' => 100]);
        $buyerA = User::factory()->create(['seedbonus' => 10000.0]);
        $buyerB = User::factory()->create(['seedbonus' => 10000.0]);

        $this->repository->consumeToBuyTorrent($buyerA->id, $torrent->id);
        $this->repository->consumeToBuyTorrent($buyerB->id, $torrent->id);

        $this->assertSame(2, TorrentBuyLog::query()->where('torrent_id', $torrent->id)->count());
    }

    public function test_consume_to_buy_torrent_moves_money_and_notifies(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'torrent.tax_factor'],
            ['value' => '0.2']
        );
        Settings::resetCache();

        $owner = User::factory()->create(['seedbonus' => 0]);
        $torrent = Torrent::factory()->create(['owner' => $owner->id, 'price' => 100]);
        $buyer = User::factory()->create(['seedbonus' => 1000.0]);

        $buyLog = $this->repository->consumeToBuyTorrent($buyer->id, $torrent->id);

        $this->assertSame(900.0, (float) DB::table('users')->where('id', $buyer->id)->value('seedbonus'));
        // price * (1 - 0.2) = 80 credited to the owner.
        $this->assertSame(80.0, (float) DB::table('users')->where('id', $owner->id)->value('seedbonus'));
        $this->assertSame(100, (int) $buyLog->price);
        $this->assertSame((int) $buyer->id, (int) $buyLog->uid);
        $this->assertSame((int) $torrent->id, (int) $buyLog->torrent_id);
        $this->assertNotNull($buyLog->channel);
        $this->assertSame(1, DB::table('messages')->where('receiver', $buyer->id)->count());
        $this->assertSame(1, DB::table('outbox_events')
            ->where('aggregate_type', 'torrent')
            ->where('event_type', 'purchase.completed')
            ->where('aggregate_id', $torrent->id)
            ->count());
    }

    public function test_consume_to_buy_torrent_tax_factor_zero_credits_full_price(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'torrent.tax_factor'],
            ['value' => '0']
        );
        Settings::resetCache();

        $owner = User::factory()->create(['seedbonus' => 0]);
        $torrent = Torrent::factory()->create(['owner' => $owner->id, 'price' => 100]);
        $buyer = User::factory()->create(['seedbonus' => 1000.0]);

        $this->repository->consumeToBuyTorrent($buyer->id, $torrent->id);

        $this->assertSame(100.0, (float) DB::table('users')->where('id', $owner->id)->value('seedbonus'));
    }

    public function test_consume_to_buy_torrent_tax_factor_one_credits_nothing(): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => 'torrent.tax_factor'],
            ['value' => '1']
        );
        Settings::resetCache();

        $owner = User::factory()->create(['seedbonus' => 0]);
        $torrent = Torrent::factory()->create(['owner' => $owner->id, 'price' => 100]);
        $buyer = User::factory()->create(['seedbonus' => 1000.0]);

        $this->repository->consumeToBuyTorrent($buyer->id, $torrent->id);

        $this->assertSame(0.0, (float) DB::table('users')->where('id', $owner->id)->value('seedbonus'));
    }

    public function test_consume_to_cancel_hit_and_run_prepends_comment(): void
    {
        $user = User::factory()->create(['seedbonus' => 10000.0]);
        $hitAndRun = HitAndRun::factory()->create([
            'uid' => $user->id,
            'status' => HitAndRunStatus::INSPECTING->value,
            'comment' => 'previous note',
        ]);

        $this->repository->consumeToCancelHitAndRun($user->id, $hitAndRun->id);

        $comment = (string) HitAndRun::query()->where('id', $hitAndRun->id)->value('comment');
        $this->assertStringContainsString('previous note', $comment);
        $this->assertStringContainsString("\n", $comment);
        $this->assertTrue(str_ends_with($comment, 'previous note'));
    }
}
