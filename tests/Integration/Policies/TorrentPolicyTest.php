<?php

declare(strict_types=1);

namespace Tests\Integration\Policies;

use App\Contracts\Repositories\ToolRepositoryInterface;
use App\Enums\UserClass;
use App\Models\Torrent;
use App\Models\User;
use App\Policies\TorrentPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class TorrentPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private TorrentPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new TorrentPolicy;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_view_denies_banned_torrent_without_permission(): void
    {
        $this->grantPermissions([]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        /** @var User $owner */
        $owner = User::factory()->create();
        $torrent = new Torrent(['banned' => 1, 'owner' => $owner->id]);
        $torrent->id = 123456;

        $this->assertFalse($this->policy->view($viewer, $torrent));
    }

    public function test_view_allows_banned_torrent_with_seebanned_permission(): void
    {
        $this->grantPermissions(['seebanned' => 1]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        /** @var User $owner */
        $owner = User::factory()->create();
        $torrent = new Torrent(['banned' => 1, 'owner' => $owner->id]);
        $torrent->id = 123456;

        $this->assertTrue($this->policy->view($viewer, $torrent));
    }

    public function test_view_allows_owner_viewing_own_banned_torrent(): void
    {
        $this->grantPermissions([]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        $torrent = new Torrent(['banned' => 1, 'owner' => $viewer->id]);
        $torrent->id = 123456;

        $this->assertTrue($this->policy->view($viewer, $torrent));
    }

    public function test_view_allows_non_banned_torrent_for_regular_user(): void
    {
        $this->grantPermissions([]);
        /** @var User $viewer */
        $viewer = User::factory()->create();
        /** @var User $owner */
        $owner = User::factory()->create();
        $torrent = new Torrent(['banned' => 0, 'owner' => $owner->id]);
        $torrent->id = 123456;

        $this->assertTrue($this->policy->view($viewer, $torrent));
    }

    public function test_before_returns_true_for_staffleader_on_non_download_ability(): void
    {
        /** @var User $staff */
        $staff = User::factory()->class(UserClass::STAFFLEADER->value)->create();

        $this->assertTrue($this->policy->before($staff, 'view'));
    }

    public function test_before_returns_null_for_download_ability_even_for_staffleader(): void
    {
        /** @var User $staff */
        $staff = User::factory()->class(UserClass::STAFFLEADER->value)->create();

        $this->assertNull($this->policy->before($staff, 'download'));
    }

    public function test_before_returns_null_for_regular_user(): void
    {
        /** @var User $viewer */
        $viewer = User::factory()->create();

        $this->assertNull($this->policy->before($viewer, 'view'));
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
