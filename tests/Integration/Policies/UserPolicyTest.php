<?php

declare(strict_types=1);

namespace Tests\Integration\Policies;

use App\Contracts\Repositories\ToolRepositoryInterface;
use App\Enums\UserClass;
use App\Enums\UserPrivacy;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class UserPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private UserPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new UserPolicy;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_view_allows_self_despite_strong_privacy(): void
    {
        $this->grantPermissions([]);
        /** @var User $user */
        $user = User::factory()->create(['privacy' => UserPrivacy::STRONG->value]);
        $this->actingAs($user);

        $this->assertTrue($this->policy->view($user, $user));
    }

    public function test_view_allows_normal_privacy_for_unrelated_viewer(): void
    {
        $this->grantPermissions([]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        /** @var User $model */
        $model = User::factory()->create(['privacy' => UserPrivacy::NORMAL->value]);
        $this->actingAs($viewer);

        $this->assertTrue($this->policy->view($viewer, $model));
    }

    public function test_view_denies_strong_privacy_to_unrelated_viewer_without_permission(): void
    {
        $this->grantPermissions([]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        /** @var User $model */
        $model = User::factory()->create(['privacy' => UserPrivacy::STRONG->value]);
        $this->actingAs($viewer);

        $this->assertFalse($this->policy->view($viewer, $model));
    }

    public function test_view_allows_staffleader_despite_strong_privacy(): void
    {
        $this->grantPermissions([]);
        /** @var User $staff */
        $staff = User::factory()->class(UserClass::STAFFLEADER->value)->create();
        /** @var User $model */
        $model = User::factory()->create(['privacy' => UserPrivacy::STRONG->value]);
        $this->actingAs($staff);

        $this->assertTrue($this->policy->view($staff, $model));
    }

    public function test_view_email_open_for_low_privacy_stranger(): void
    {
        $this->grantPermissions([]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        /** @var User $model */
        $model = User::factory()->create(['privacy' => UserPrivacy::LOW->value]);
        $this->actingAs($viewer);

        $this->assertTrue($this->policy->viewEmail($viewer, $model));
    }

    public function test_view_email_hidden_for_normal_privacy_stranger(): void
    {
        $this->grantPermissions([]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        /** @var User $model */
        $model = User::factory()->create(['privacy' => UserPrivacy::NORMAL->value]);
        $this->actingAs($viewer);

        $this->assertFalse($this->policy->viewEmail($viewer, $model));
    }

    public function test_view_email_allows_self_at_any_privacy(): void
    {
        $this->grantPermissions([]);
        /** @var User $user */
        $user = User::factory()->create(['privacy' => UserPrivacy::STRONG->value]);
        $this->actingAs($user);

        $this->assertTrue($this->policy->viewEmail($user, $user));
    }

    public function test_view_email_allows_confidential_permission_holder(): void
    {
        // Permissions resolve through per-user permission rows (plus the
        // staffleader override) — not the legacy class map — so the holder
        // here is a regular-class user carrying the userprofile permission.
        $this->grantPermissions(['userprofile' => 1]);
        /** @var User $holder */
        $holder = User::factory()->create();
        /** @var User $model */
        $model = User::factory()->create(['privacy' => UserPrivacy::NORMAL->value]);
        $this->actingAs($holder);

        $this->assertTrue($this->policy->viewEmail($holder, $model));
    }

    public function test_create_denied_for_moderator_allowed_for_administrator(): void
    {
        $this->grantPermissions([]);
        /** @var User $moderator */
        $moderator = User::factory()->class(UserClass::MODERATOR->value)->create();
        $this->actingAs($moderator);
        $this->assertFalse((bool) $this->policy->create($moderator));

        /** @var User $admin */
        $admin = User::factory()->class(UserClass::ADMINISTRATOR->value)->create();
        $this->actingAs($admin);
        $this->assertTrue((bool) $this->policy->create($admin));
    }

    public function test_update_delete_follow_administrator_threshold(): void
    {
        $this->grantPermissions([]);
        /** @var User $target */
        $target = User::factory()->create();
        /** @var User $moderator */
        $moderator = User::factory()->class(UserClass::MODERATOR->value)->create();
        $this->actingAs($moderator);
        $this->assertFalse((bool) $this->policy->update($moderator, $target));
        $this->assertFalse((bool) $this->policy->delete($moderator, $target));

        /** @var User $admin */
        $admin = User::factory()->class(UserClass::ADMINISTRATOR->value)->create();
        $this->actingAs($admin);
        $this->assertTrue((bool) $this->policy->update($admin, $target));
        $this->assertTrue((bool) $this->policy->delete($admin, $target));
    }

    /** @param  array<string, mixed>  $permissions */
    private function grantPermissions(array $permissions): void
    {
        /** @var ToolRepositoryInterface&MockInterface $repo */
        $repo = Mockery::mock(ToolRepositoryInterface::class);
        $repo->shouldReceive('listUserAllPermissions')->andReturn($permissions);
        app()->instance(ToolRepositoryInterface::class, $repo);
    }
}
