<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Cleanup;

use App\Enums\UserClass;
use App\Services\Cleanup\Tasks\UserClassManagementTask;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Behavioural pin tests for the demotion/ban half of class management:
 * ratio-based demotion one step down the ladder, demotion of low-ratio
 * Users to peasant with leech warning, and banning of expired warnings.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UserClassManagementTaskTest extends TestCase
{
    private UserClassManagementTask $task;

    protected function setUp(): void
    {
        parent::setUp();

        DB::beginTransaction();
        $this->task = app(UserClassManagementTask::class);
    }

    protected function tearDown(): void
    {
        DB::rollBack();

        parent::tearDown();
    }

    public function test_veteran_below_demotion_ratio_drops_to_elite(): void
    {
        // Zero out the rest of the demotion chain: seeded defaults are
        // non-zero and a single run cascades a low-ratio user down multiple
        // steps (Veteran -> Elite -> Power -> User).
        $this->seedSettings([
            'account.vuderatio' => '0.5',
            'account.euderatio' => '0',
            'account.puderatio' => '0',
            'account.uuderatio' => '0',
        ]);

        $attributes = [
            'class' => UserClass::VETERAN_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
        ];
        $below = $this->insertUser(array_merge($attributes, [
            'uploaded' => (int) (0.4 * 2 * 1024 * 1024 * 1024),
        ]));
        $above = $this->insertUser(array_merge($attributes, [
            'uploaded' => (int) (0.6 * 2 * 1024 * 1024 * 1024),
        ]));

        $this->task->manageUserClasses();

        $this->assertSame(
            UserClass::ELITE_USER->value,
            (int) DB::table('users')->where('id', $below)->value('class'),
        );
        $this->assertSame(
            UserClass::VETERAN_USER->value,
            (int) DB::table('users')->where('id', $above)->value('class'),
        );
    }

    public function test_user_with_low_ratio_demoted_to_peasant_with_leech_warning(): void
    {
        $this->seedSettings([
            'account.psdlone' => '1',
            'account.psratioone' => '0.4',
            'account.deletepeasant' => '30',
        ]);

        $uid = $this->insertUser([
            'class' => UserClass::USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => (int) (0.3 * 2 * 1024 * 1024 * 1024),
        ]);

        $before = time();
        $this->task->manageUserClasses();
        $after = time();

        $user = DB::table('users')->where('id', $uid)->first();
        $this->assertNotNull($user);
        $this->assertSame(UserClass::PEASANT->value, (int) $user->class);
        $this->assertSame(1, (int) $user->leechwarn);
        $expectedMin = $before + 30 * 86400;
        $expectedMax = $after + 30 * 86400;
        $until = strtotime((string) $user->leechwarnuntil);
        $this->assertGreaterThanOrEqual($expectedMin, $until);
        $this->assertLessThanOrEqual($expectedMax, $until);
    }

    public function test_user_below_download_floor_keeps_class(): void
    {
        $this->seedSettings([
            'account.psdlone' => '1',
            'account.psratioone' => '0.4',
        ]);

        $uid = $this->insertUser([
            'class' => UserClass::USER->value,
            'downloaded' => 1024 * 1024 * 1024,
            'uploaded' => 0,
        ]);

        $this->task->manageUserClasses();

        $this->assertSame(
            UserClass::USER->value,
            (int) DB::table('users')->where('id', $uid)->value('class'),
        );
    }

    public function test_expired_leech_warning_bans_user(): void
    {
        $uid = $this->insertUser([
            'class' => UserClass::USER->value,
            'leechwarn' => 1,
            'leechwarnuntil' => now()->subDay()->toDateTimeString(),
        ]);

        $this->task->manageUserClasses();

        $user = DB::table('users')->where('id', $uid)->first();
        $this->assertNotNull($user);
        $this->assertSame(0, (int) $user->enabled);
        $this->assertDatabaseHas('user_ban_logs', ['uid' => $uid]);
    }

    public function test_unexpired_leech_warning_does_not_ban(): void
    {
        $uid = $this->insertUser([
            'class' => UserClass::USER->value,
            'leechwarn' => 1,
            'leechwarnuntil' => now()->addDay()->toDateTimeString(),
        ]);

        $this->task->manageUserClasses();

        $this->assertSame(
            1,
            (int) DB::table('users')->where('id', $uid)->value('enabled'),
        );
    }

    public function test_vip_is_exempt_from_leech_warning_ban(): void
    {
        $uid = $this->insertUser([
            'class' => UserClass::VIP->value,
            'leechwarn' => 1,
            'leechwarnuntil' => now()->subDay()->toDateTimeString(),
        ]);

        $this->task->manageUserClasses();

        $this->assertSame(
            1,
            (int) DB::table('users')->where('id', $uid)->value('enabled'),
        );
    }

    public function test_donor_is_exempt_from_leech_warning_ban(): void
    {
        $uid = $this->insertUser([
            'class' => UserClass::USER->value,
            'donor' => 1,
            'leechwarn' => 1,
            'leechwarnuntil' => now()->subDay()->toDateTimeString(),
        ]);

        $this->task->manageUserClasses();

        $this->assertSame(
            1,
            (int) DB::table('users')->where('id', $uid)->value('enabled'),
        );
    }

    /** @param array<string, string> $overrides */
    private function seedSettings(array $overrides): void
    {
        foreach ($overrides as $name => $value) {
            DB::table('settings')->updateOrInsert(
                ['name' => $name],
                ['value' => $value, 'autoload' => 1],
            );
        }

        Settings::resetCache();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function insertUser(array $attributes): int
    {
        return (int) DB::table('users')->insertGetId(array_merge([
            'username' => 'demote-'.bin2hex(random_bytes(4)),
            'email' => bin2hex(random_bytes(4)).'@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => bin2hex(random_bytes(16)),
            'enabled' => 1,
            'donor' => 0,
            'invites' => 0,
            'leechwarn' => 0,
            'added' => now()->subYears(2)->toDateTimeString(),
        ], $attributes));
    }
}
