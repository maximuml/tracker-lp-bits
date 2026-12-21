<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Enums\UserClass as UserClassEnum;
use App\Models\AgentAllow;
use App\Models\AgentDeny;
use App\Models\HitAndRun;
use App\Models\IpLog;
use App\Models\NexusModel;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\TorrentState;
use App\Models\User;
use App\Policies\AgentAllowPolicy;
use App\Policies\AgentDenyPolicy;
use App\Policies\CodecPolicy;
use App\Policies\HitAndRunPolicy;
use App\Policies\IpLogPolicy;
use App\Policies\SettingPolicy;
use App\Policies\TagPolicy;
use App\Policies\TorrentStatePolicy;
use App\Policies\UsercpPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Authorization matrix for the Filament/resource policies that had zero
 * coverage. A flipped class comparison in any of these gates the admin
 * panel open to regular users; a flipped viewAny/view leaks staff data.
 * Every assertion is a direct pin of the class-threshold boundary:
 * one class below the threshold must be denied, the threshold class allowed.
 */
#[TestCategory(TestCategory::PURE_UNIT, TestCategory::MUTATION)]
final class PolicyMatrixTest extends TestCase
{
    private function userAt(int $class, int $id = 42): User
    {
        $user = new User;
        $user->id = $id;
        $user->class = $class;

        return $user;
    }

    // ─── SYSOP-threshold policies: mutating abilities ───────────────

    /**
     * @return array<string, array{0: AgentAllowPolicy|AgentDenyPolicy|HitAndRunPolicy, 1: AgentAllow|AgentDeny|HitAndRun}>
     */
    public static function sysopPolicies(): array
    {
        return [
            'AgentAllow' => [new AgentAllowPolicy, new AgentAllow],
            'AgentDeny' => [new AgentDenyPolicy, new AgentDeny],
            'HitAndRun' => [new HitAndRunPolicy, new HitAndRun],
        ];
    }

    #[DataProvider('sysopPolicies')]
    public function test_mutations_denied_one_class_below_threshold(AgentAllowPolicy|AgentDenyPolicy|HitAndRunPolicy $policy, AgentAllow|AgentDeny|HitAndRun $model): void
    {
        $admin = $this->userAt(UserClassEnum::ADMINISTRATOR->value);

        $this->assertFalse((bool) $policy->create($admin));
        $this->assertFalse((bool) $policy->update($admin, $model));
        $this->assertFalse((bool) $policy->delete($admin, $model));
    }

    #[DataProvider('sysopPolicies')]
    public function test_mutations_allowed_at_threshold(AgentAllowPolicy|AgentDenyPolicy|HitAndRunPolicy $policy, AgentAllow|AgentDeny|HitAndRun $model): void
    {
        $sysop = $this->userAt(UserClassEnum::SYSOP->value);

        $this->assertTrue((bool) $policy->create($sysop));
        $this->assertTrue((bool) $policy->update($sysop, $model));
        $this->assertTrue((bool) $policy->delete($sysop, $model));
    }

    #[DataProvider('sysopPolicies')]
    public function test_mutations_denied_for_regular_user(AgentAllowPolicy|AgentDenyPolicy|HitAndRunPolicy $policy, AgentAllow|AgentDeny|HitAndRun $model): void
    {
        $user = $this->userAt(UserClassEnum::USER->value);

        $this->assertFalse((bool) $policy->create($user));
        $this->assertFalse((bool) $policy->update($user, $model));
        $this->assertFalse((bool) $policy->delete($user, $model));
    }

    // ─── read abilities that are TRUE for everyone ──────────────────

    #[DataProvider('sysopPolicies')]
    public function test_read_open_to_regular_users(AgentAllowPolicy|AgentDenyPolicy|HitAndRunPolicy $policy, AgentAllow|AgentDeny|HitAndRun $model): void
    {
        $user = $this->userAt(UserClassEnum::USER->value);

        $this->assertTrue((bool) $policy->viewAny($user));
        $this->assertTrue((bool) $policy->view($user, $model));
    }

    // ─── Codec: everything behind SYSOP ─────────────────────────────

    public function test_codec_read_denied_below_sysop(): void
    {
        $policy = new CodecPolicy;
        $codec = new class extends NexusModel
        {
            protected $table = 'codecs';
        };
        $admin = $this->userAt(UserClassEnum::ADMINISTRATOR->value);

        $this->assertFalse((bool) $policy->viewAny($admin));
        $this->assertFalse((bool) $policy->view($admin, $codec));
        $this->assertFalse((bool) $policy->create($admin));
    }

    public function test_codec_read_allowed_at_sysop(): void
    {
        $policy = new CodecPolicy;
        $codec = new class extends NexusModel
        {
            protected $table = 'codecs';
        };
        $sysop = $this->userAt(UserClassEnum::SYSOP->value);

        $this->assertTrue((bool) $policy->viewAny($sysop));
        $this->assertTrue((bool) $policy->delete($sysop, $codec));
    }

    // ─── IpLog: create/update are hard-false even at SYSOP ──────────

    public function test_iplog_create_update_false_even_for_sysop(): void
    {
        $policy = new IpLogPolicy;
        $sysop = $this->userAt(UserClassEnum::SYSOP->value);
        $log = new IpLog;

        $this->assertFalse($policy->create($sysop));
        $this->assertFalse($policy->update($sysop, $log));
        $this->assertTrue($policy->viewAny($sysop));
        $this->assertTrue($policy->delete($sysop, $log));
    }

    public function test_iplog_read_denied_below_sysop(): void
    {
        $policy = new IpLogPolicy;
        $admin = $this->userAt(UserClassEnum::ADMINISTRATOR->value);

        $this->assertFalse($policy->viewAny($admin));
        $this->assertFalse($policy->view($admin, new IpLog));
    }

    // ─── Setting: create/delete hard-false, update at SYSOP ─────────

    public function test_setting_create_delete_false_even_for_sysop(): void
    {
        $policy = new SettingPolicy;
        $sysop = $this->userAt(UserClassEnum::SYSOP->value);

        $this->assertFalse((bool) $policy->create($sysop));
        $this->assertFalse((bool) $policy->delete($sysop, new Setting));
        $this->assertTrue((bool) $policy->update($sysop, new Setting));
    }

    public function test_setting_update_denied_below_sysop(): void
    {
        $policy = new SettingPolicy;
        $admin = $this->userAt(UserClassEnum::ADMINISTRATOR->value);

        $this->assertFalse((bool) $policy->update($admin, new Setting));
        $this->assertFalse((bool) $policy->viewAny($admin));
    }

    // ─── Tag / TorrentState: ADMINISTRATOR threshold ────────────────

    public function test_tag_mutations_denied_for_moderator_allowed_for_administrator(): void
    {
        $policy = new TagPolicy;
        $tag = new Tag;
        $moderator = $this->userAt(UserClassEnum::MODERATOR->value);
        $admin = $this->userAt(UserClassEnum::ADMINISTRATOR->value);

        $this->assertFalse((bool) $policy->create($moderator));
        $this->assertFalse((bool) $policy->update($moderator, $tag));
        $this->assertFalse((bool) $policy->delete($moderator, $tag));

        $this->assertTrue((bool) $policy->create($admin));
        $this->assertTrue((bool) $policy->update($admin, $tag));
        $this->assertTrue((bool) $policy->delete($admin, $tag));
    }

    public function test_torrent_state_mutations_follow_administrator_threshold(): void
    {
        $policy = new TorrentStatePolicy;
        $state = new TorrentState;
        $moderator = $this->userAt(UserClassEnum::MODERATOR->value);
        $admin = $this->userAt(UserClassEnum::ADMINISTRATOR->value);

        $this->assertFalse((bool) $policy->delete($moderator, $state));
        $this->assertTrue((bool) $policy->delete($admin, $state));
    }

    public function test_tag_and_torrent_state_read_open_to_regular_users(): void
    {
        $user = $this->userAt(UserClassEnum::USER->value);

        $this->assertTrue((bool) (new TagPolicy)->viewAny($user));
        $this->assertTrue((bool) (new TorrentStatePolicy)->viewAny($user));
    }

    // ─── BasePolicy::before — the STAFFLEADER override ──────────────

    public function test_before_grants_regular_abilities_at_staffleader(): void
    {
        $leader = $this->userAt(UserClassEnum::STAFFLEADER->value);

        $this->assertTrue((bool) (new IpLogPolicy)->before($leader, 'viewAny'));
        $this->assertTrue((bool) (new IpLogPolicy)->before($leader, 'view'));
        $this->assertTrue((bool) (new IpLogPolicy)->before($leader, 'delete'));
        $this->assertTrue((bool) (new SettingPolicy)->before($leader, 'viewAny'));
        $this->assertTrue((bool) (new SettingPolicy)->before($leader, 'update'));
    }

    public function test_before_denies_hard_denied_abilities_even_at_staffleader(): void
    {
        $leader = $this->userAt(UserClassEnum::STAFFLEADER->value);

        // system-managed records stay read-only even for the top class:
        // ip-log rows are audit writes, settings rows are seeded
        $this->assertFalse((bool) (new IpLogPolicy)->before($leader, 'create'));
        $this->assertFalse((bool) (new IpLogPolicy)->before($leader, 'update'));
        $this->assertFalse((bool) (new SettingPolicy)->before($leader, 'create'));
        $this->assertFalse((bool) (new SettingPolicy)->before($leader, 'delete'));
    }

    public function test_before_returns_null_below_staffleader_for_regular_abilities(): void
    {
        $sysop = $this->userAt(UserClassEnum::SYSOP->value);

        $this->assertNull((new IpLogPolicy)->before($sysop, 'viewAny'));
        $this->assertNull((new SettingPolicy)->before($sysop, 'update'));
    }

    // ─── Usercp: self-service only ──────────────────────────────────

    public function test_usercp_allows_only_self_edits(): void
    {
        $policy = new UsercpPolicy;
        $self = $this->userAt(UserClassEnum::USER->value, 7);
        $other = $this->userAt(UserClassEnum::USER->value, 8);

        $this->assertTrue($policy->updatePersonal($self, $self));
        $this->assertTrue($policy->updateSecurity($self, $self));
        $this->assertFalse($policy->updatePersonal($self, $other));
        $this->assertFalse($policy->updateSecurity($self, $other));
    }

    public function test_usercp_before_disables_staff_leader_override(): void
    {
        $policy = new UsercpPolicy;
        $staffLeader = $this->userAt(UserClassEnum::STAFFLEADER->value, 1);

        // Returning null (not true) means the ownership check in each
        // method decides — a staff leader must not mutate other users'
        // settings through these self-service abilities.
        $this->assertNull($policy->before($staffLeader, 'updatePersonal'));
        $this->assertNull($policy->before($staffLeader, 'updateSecurity'));
    }
}
