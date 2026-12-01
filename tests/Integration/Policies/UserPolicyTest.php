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

    /** @param  array<string, mixed>  $permissions */
    private function grantPermissions(array $permissions): void
    {
        /** @var ToolRepositoryInterface&MockInterface $repo */
        $repo = Mockery::mock(ToolRepositoryInterface::class);
        $repo->shouldReceive('listUserAllPermissions')->andReturn($permissions);
        app()->instance(ToolRepositoryInterface::class, $repo);
    }
}
