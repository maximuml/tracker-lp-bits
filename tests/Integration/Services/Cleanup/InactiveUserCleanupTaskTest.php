<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Cleanup;

use App\Enums\UserClass;
use App\Enums\UserStatus;
use App\Services\Cleanup\Tasks\InactiveUserCleanupTask;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Behavioural pin tests for inactive-account cleanup: the no-transfer
 * inactivity gates (transfer protection, class protection, time direction)
 * and the final destruction of long-disabled accounts.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class InactiveUserCleanupTaskTest extends TestCase
{
    private InactiveUserCleanupTask $task;

    protected function setUp(): void
    {
        parent::setUp();

        DB::beginTransaction();
        $this->task = app(InactiveUserCleanupTask::class);
    }

    protected function tearDown(): void
    {
        DB::rollBack();

        parent::tearDown();
    }

    public function test_inactive_no_transfer_user_is_disabled(): void
    {
        $this->seedInactivitySettings();

        $inactive = $this->insertUser([
            'last_access' => now()->subDays(100)->toDateTimeString(),
            'uploaded' => 0,
            'downloaded' => 0,
        ]);
        $active = $this->insertUser([
            'last_access' => now()->subDay()->toDateTimeString(),
            'uploaded' => 0,
            'downloaded' => 0,
        ]);

        $this->task->disableInactiveUsers();

        $this->assertSame(0, (int) DB::table('users')->where('id', $inactive)->value('enabled'));
        $this->assertSame(1, (int) DB::table('users')->where('id', $active)->value('enabled'));
    }

    public function test_user_with_real_transfer_is_protected(): void
    {
        $this->seedInactivitySettings();

        $uid = $this->insertUser([
            'last_access' => now()->subDays(100)->toDateTimeString(),
            'uploaded' => 5000,
            'downloaded' => 3000,
        ]);

        $this->task->disableInactiveUsers();

        $this->assertSame(1, (int) DB::table('users')->where('id', $uid)->value('enabled'));
    }

    public function test_never_delete_class_is_protected(): void
    {
        $this->seedInactivitySettings();

        // neverdelete = 6 (Veteran): users at or above it are immune.
        $uid = $this->insertUser([
            'class' => UserClass::VETERAN_USER->value,
            'last_access' => now()->subDays(100)->toDateTimeString(),
            'uploaded' => 0,
            'downloaded' => 0,
        ]);

        $this->task->disableInactiveUsers();

        $this->assertSame(1, (int) DB::table('users')->where('id', $uid)->value('enabled'));
    }

    public function test_long_disabled_account_is_destroyed(): void
    {
        $this->seedInactivitySettings(['account.destroy_disabled' => '30']);

        $doomed = $this->insertUser([
            'enabled' => 0,
            'last_access' => now()->subDays(100)->toDateTimeString(),
        ]);
        $recentlyDisabled = $this->insertUser([
            'enabled' => 0,
            'last_access' => now()->subDay()->toDateTimeString(),
        ]);

        $this->task->disableInactiveUsers();

        $this->assertSame(0, DB::table('users')->where('id', $doomed)->count());
        $this->assertSame(1, DB::table('users')->where('id', $recentlyDisabled)->count());
    }

    /** @param array<string, string> $overrides */
    private function seedInactivitySettings(array $overrides = []): void
    {
        $settings = array_merge([
            'account.deletenotransfer' => '60',
            'account.deletenotransfertwo' => '0',
            'account.deleteunpacked' => '0',
            'account.deletepacked' => '0',
            'account.destroy_disabled' => '0',
            'account.neverdelete' => '6',
            'account.neverdeletepacked' => '3',
            'main.iniupload' => '0',
        ], $overrides);

        foreach ($settings as $name => $value) {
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
            'username' => 'inactive-'.bin2hex(random_bytes(4)),
            'email' => bin2hex(random_bytes(4)).'@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => bin2hex(random_bytes(16)),
            'enabled' => 1,
            'parked' => 0,
            'status' => UserStatus::CONFIRMED->value,
            'class' => UserClass::USER->value,
            'invites' => 0,
            'added' => now()->subYears(2)->toDateTimeString(),
            'last_access' => now()->subDays(100)->toDateTimeString(),
        ], $attributes));
    }
}
