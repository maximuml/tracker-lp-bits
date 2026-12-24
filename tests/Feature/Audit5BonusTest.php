<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\Message;
use App\Models\User;
use App\Repositories\MessageLookupRepository;
use App\Repositories\UserModerationInviteCommand;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit wave 5 bonus/accounting regressions (N24/N30).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class Audit5BonusTest extends TestCase
{
    use DatabaseTransactions;

    public function test_unread_count_excludes_deleted_messages(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var User $sender */
        $sender = User::factory()->create();
        Message::query()->insert([
            'sender' => $sender->id,
            'receiver' => $user->id,
            'subject' => 'x',
            'msg' => 'x',
            'added' => Carbon::now(),
            'unread' => 1,
            'location' => 0,
        ]);

        // Audit5 N24: location=0 (deleted for receiver) must not count.
        $this->assertSame(0, app(MessageLookupRepository::class)->countUnreadFor((int) $user->id));
    }

    public function test_invite_debit_consumes_only_usable_invites(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $mk = function (array $over) use ($user) {
            return (int) DB::table('invites')->insertGetId(array_merge([
                'inviter' => $user->id,
                'invitee' => '',
                'hash' => bin2hex(random_bytes(8)),
                'valid' => 0,
                'expired_at' => null,
                'created_at' => Carbon::now(),
            ], $over));
        };
        $expired = $mk(['expired_at' => Carbon::now()->subDay()->toDateTimeString()]);
        $usable = $mk(['expired_at' => Carbon::now()->addDays(5)->toDateTimeString()]);

        // Audit5 N30: debiting 1 must consume the usable invite (expired
        // rows are worthless cleanup, not part of the debit).
        app(UserModerationInviteCommand::class)->addTemporaryInvite(null, $user, 'decrement', 1, null);

        $this->assertNull(Invite::find($usable), 'usable invite should be consumed by the debit');
        $this->assertNull(Invite::find($expired), 'expired invite is cleaned up');
    }

    public function test_invite_debit_fails_when_not_enough_usable(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        DB::table('invites')->insert([
            'inviter' => $user->id,
            'invitee' => '',
            'hash' => bin2hex(random_bytes(8)),
            'valid' => 0,
            'expired_at' => Carbon::now()->subDay()->toDateTimeString(),
            'created_at' => Carbon::now(),
        ]);

        $this->expectException(\RuntimeException::class);
        app(UserModerationInviteCommand::class)->addTemporaryInvite(null, $user, 'decrement', 1, null);
    }
}
