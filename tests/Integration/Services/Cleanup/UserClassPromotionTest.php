<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Cleanup;

use App\Enums\UserClass;
use App\Services\Cleanup\UserClassPromotion;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Pin test for the reduced auto-promotion ladder: promotions follow
 * UserClass::autoPromotable() (User → Power → Elite → Veteran →
 * Ultimate) instead of the numeric class±1 chain, and retired tiers
 * (Crazy/Insane/Extreme/Nexus Master) are no longer reachable.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UserClassPromotionTest extends TestCase
{
    private UserClassPromotion $promotion;

    protected function setUp(): void
    {
        parent::setUp();

        DB::beginTransaction();
        $this->promotion = app(UserClassPromotion::class);
    }

    protected function tearDown(): void
    {
        DB::rollBack();

        parent::tearDown();
    }

    public function test_elite_user_promotes_to_veteran_on_the_new_chain(): void
    {
        $this->setVeteranPromotionSettings();

        $uid = $this->insertUser([
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
        ]);

        $this->promotion->promoteUsersByClass();

        $user = DB::table('users')->where('id', $uid)->first();
        $this->assertNotNull($user);
        $this->assertSame(UserClass::VETERAN_USER->value, (int) $user->class);
        $this->assertSame(UserClass::VETERAN_USER->value, (int) $user->max_class_once);
        // First-time reaching Veteran grants the seeded 3 invites.
        $this->assertSame(3, (int) $user->invites);
    }

    public function test_missing_promotion_dl_disables_that_tier(): void
    {
        $this->setVeteranPromotionSettings();
        DB::table('settings')->where('name', 'account.vudl')->delete();
        Settings::resetCache();

        $uid = $this->insertUser([
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
        ]);

        $this->promotion->promoteUsersByClass();

        $this->assertSame(
            UserClass::ELITE_USER->value,
            (int) DB::table('users')->where('id', $uid)->value('class'),
        );
    }

    public function test_missing_promotion_ratio_means_no_ratio_gate(): void
    {
        $this->setVeteranPromotionSettings();
        DB::table('settings')->where('name', 'account.vuprratio')->delete();
        Settings::resetCache();

        $uid = $this->insertUser([
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
        ]);

        $this->promotion->promoteUsersByClass();

        $this->assertSame(
            UserClass::VETERAN_USER->value,
            (int) DB::table('users')->where('id', $uid)->value('class'),
        );
    }

    public function test_missing_promotion_time_means_no_membership_gate(): void
    {
        $this->setVeteranPromotionSettings();
        DB::table('settings')->where('name', 'account.vutime')->delete();
        Settings::resetCache();

        $uid = $this->insertUser([
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
            'added' => now()->subDay()->toDateTimeString(),
        ]);

        $this->promotion->promoteUsersByClass();

        $this->assertSame(
            UserClass::VETERAN_USER->value,
            (int) DB::table('users')->where('id', $uid)->value('class'),
        );
    }

    public function test_promotion_grants_zero_invites_when_tier_missing_from_map(): void
    {
        $this->setVeteranPromotionSettings();
        DB::table('settings')->updateOrInsert(
            ['name' => 'account.getInvitesByPromotion'],
            ['value' => '{"2":"1","3":"0","8":"5"}', 'autoload' => 1],
        );
        Settings::resetCache();

        $uid = $this->insertUser([
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
            'invites' => 0,
        ]);

        $this->promotion->promoteUsersByClass();

        $user = DB::table('users')->where('id', $uid)->first();
        $this->assertNotNull($user);
        $this->assertSame(UserClass::VETERAN_USER->value, (int) $user->class);
        $this->assertSame(0, (int) $user->invites);
    }

    public function test_stale_retired_tier_is_not_a_promotion_candidate(): void
    {
        $this->setVeteranPromotionSettings();

        // Veteran promotion sources Elite users on the new chain; a user
        // stuck on a stale legacy value (5 = retired Insane) cannot jump
        // into the ladder.
        $uid = $this->insertUser([
            'class' => 5,
            'max_class_once' => 5,
            'downloaded' => 10 * 1024 * 1024 * 1024,
            'uploaded' => 10 * 1024 * 1024 * 1024,
            'seed_points' => 999999,
        ]);

        $this->promotion->promoteUsersByClass();

        $this->assertSame(
            5,
            (int) DB::table('users')->where('id', $uid)->value('class'),
        );
    }

    public function test_user_registered_after_cutoff_is_not_promoted(): void
    {
        $this->setVeteranPromotionSettings();
        DB::table('settings')->updateOrInsert(
            ['name' => 'account.vutime'],
            ['value' => '4', 'autoload' => 1],
        );
        Settings::resetCache();

        $attributes = [
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
        ];
        $tooNew = $this->insertUser(array_merge($attributes, [
            'added' => now()->subWeek()->toDateTimeString(),
        ]));
        $oldEnough = $this->insertUser(array_merge($attributes, [
            'added' => now()->subWeeks(6)->toDateTimeString(),
        ]));

        $this->promotion->promoteUsersByClass();

        $this->assertSame(
            UserClass::ELITE_USER->value,
            (int) DB::table('users')->where('id', $tooNew)->value('class'),
        );
        $this->assertSame(
            UserClass::VETERAN_USER->value,
            (int) DB::table('users')->where('id', $oldEnough)->value('class'),
        );
    }

    public function test_download_threshold_boundary(): void
    {
        $this->setVeteranPromotionSettings();

        $attributes = [
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
        ];
        $exactlyAt = $this->insertUser(array_merge($attributes, [
            'downloaded' => 1024 * 1024 * 1024,
        ]));
        $oneBelow = $this->insertUser(array_merge($attributes, [
            'downloaded' => 1024 * 1024 * 1024 - 1,
        ]));

        $this->promotion->promoteUsersByClass();

        $this->assertSame(
            UserClass::VETERAN_USER->value,
            (int) DB::table('users')->where('id', $exactlyAt)->value('class'),
        );
        $this->assertSame(
            UserClass::ELITE_USER->value,
            (int) DB::table('users')->where('id', $oneBelow)->value('class'),
        );
    }

    public function test_ratio_below_minimum_is_not_promoted(): void
    {
        $this->setVeteranPromotionSettings();

        $attributes = [
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::ELITE_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'seed_points' => 0,
        ];
        // vuprratio = 0.5: ratio 0.4 fails the gate, 0.6 passes.
        $belowRatio = $this->insertUser(array_merge($attributes, [
            'uploaded' => (int) (0.4 * 2 * 1024 * 1024 * 1024),
        ]));
        $aboveRatio = $this->insertUser(array_merge($attributes, [
            'uploaded' => (int) (0.6 * 2 * 1024 * 1024 * 1024),
        ]));

        $this->promotion->promoteUsersByClass();

        $this->assertSame(
            UserClass::ELITE_USER->value,
            (int) DB::table('users')->where('id', $belowRatio)->value('class'),
        );
        $this->assertSame(
            UserClass::VETERAN_USER->value,
            (int) DB::table('users')->where('id', $aboveRatio)->value('class'),
        );
    }

    public function test_user_at_max_class_once_is_repromoted_without_invites(): void
    {
        $this->setVeteranPromotionSettings();

        // Demoted-then-requalified user: max_class_once already equals the
        // target class, so the promotion must NOT grant invites again.
        $uid = $this->insertUser([
            'class' => UserClass::ELITE_USER->value,
            'max_class_once' => UserClass::VETERAN_USER->value,
            'downloaded' => 2 * 1024 * 1024 * 1024,
            'uploaded' => 1024 * 1024 * 1024,
            'seed_points' => 0,
            'invites' => 0,
        ]);

        $this->promotion->promoteUsersByClass();

        $user = DB::table('users')->where('id', $uid)->first();
        $this->assertNotNull($user);
        $this->assertSame(UserClass::VETERAN_USER->value, (int) $user->class);
        $this->assertSame(0, (int) $user->invites);
    }

    private function setVeteranPromotionSettings(): void
    {
        foreach ([
            'account.vutime' => '0',
            'account.vudl' => '1',
            'account.vuprratio' => '0.5',
            'account.6_min_seed_points' => '0',
        ] as $name => $value) {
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
            'username' => 'promo-'.bin2hex(random_bytes(4)),
            'email' => bin2hex(random_bytes(4)).'@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => bin2hex(random_bytes(16)),
            'enabled' => 1,
            'invites' => 0,
            'added' => now()->subYears(2)->toDateTimeString(),
        ], $attributes));
    }
}
