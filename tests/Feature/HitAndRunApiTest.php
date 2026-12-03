<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\HitAndRunStatus;
use App\Enums\Permission\RoutePermissionEnum;
use App\Enums\UserClass as UserClassEnum;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\HitAndRun;
use App\Models\Snatch;
use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::HTTP_FEATURE)]
final class HitAndRunApiTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => 'null', 'app.debug' => false]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    public function test_store_accepts_hit_and_run_model_fields(): void
    {
        $this->actAsManager();
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create();
        /** @var Snatch $snatch */
        $snatch = Snatch::factory()->forUserAndTorrent($user, $torrent)->create();

        $payload = [
            'uid' => $user->id,
            'snatched_id' => $snatch->id,
            'torrent_id' => $torrent->id,
            'status' => HitAndRunStatus::UNREACHED->value,
            'comment' => 'Created through the API',
        ];

        $this->postJson('/api/v1/hr', $payload)
            ->assertOk()
            ->assertJsonPath('ret', 0);

        $this->assertDatabaseHas('hit_and_runs', $payload);
    }

    public function test_store_rejects_agent_deny_fields(): void
    {
        $this->actAsManager();

        $this->postJson('/api/v1/hr', [
            'family_id' => 1,
            'name' => 'uTorrent',
            'peer_id' => 'peer123',
            'agent' => 'uTorrent',
            'comment' => 'Wrong contract',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['uid', 'snatched_id', 'torrent_id']);

        $this->assertDatabaseMissing('hit_and_runs', ['comment' => 'Wrong contract']);
    }

    public function test_patch_updates_status_and_comment_partially(): void
    {
        $this->actAsManager();
        $hitAndRun = HitAndRun::factory()->create([
            'status' => HitAndRunStatus::INSPECTING->value,
            'comment' => '',
        ]);

        $this->patchJson('/api/v1/hr/'.$hitAndRun->id, [
            'status' => HitAndRunStatus::PARDONED->value,
            'comment' => 'Pardoned through the API',
        ])->assertOk()
            ->assertJsonPath('ret', 0);

        $this->assertDatabaseHas('hit_and_runs', [
            'id' => $hitAndRun->id,
            'uid' => $hitAndRun->uid,
            'torrent_id' => $hitAndRun->torrent_id,
            'status' => HitAndRunStatus::PARDONED->value,
            'comment' => 'Pardoned through the API',
        ]);
    }

    private function actAsManager(): void
    {
        /** @var User $manager */
        $manager = User::factory()->create(['class' => UserClassEnum::STAFFLEADER->value]);
        Sanctum::actingAs($manager, [RoutePermissionEnum::HIT_AND_RUN_MANAGE->value]);
    }
}
