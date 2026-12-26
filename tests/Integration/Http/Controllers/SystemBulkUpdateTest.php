<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Enums\UserClass;
use App\Http\Controllers\CompatRedirectController;
use App\Models\User;
use App\Support\Cache\NexusCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkUpdateTest extends SystemBulkControllerTestCase
{
    // ─── takeupdate ────────────────────────────────────────────────

    public function test_takeupdate_redirects_guest(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(CompatRedirectController::class);
        $request = Request::create('/takeupdate', 'POST');
        app()->instance('request', $request);

        $response = $controller->post($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(308, $response->getStatusCode());
        $this->assertStringContainsString('/web/system/update', $response->getTargetUrl());
    }

    public function test_takeupdate_denies_regular_user(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::USER->value);

        $response = $this->callTakeupdate(['delreport' => [1], 'setdealt' => 1]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_takeupdate_requires_report_selection(): void
    {
        $this->loginAsStaffLeader();

        $response = $this->callTakeupdate(['setdealt' => 1]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Select at least one record', (string) $response->getContent());
    }

    public function test_takeupdate_rejects_invalid_ids(): void
    {
        $this->loginAsStaffLeader();

        $response = $this->callTakeupdate(['delreport' => ['abc'], 'setdealt' => 1]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid report ids', (string) $response->getContent());
    }

    public function test_takeupdate_setdealt_marks_reports(): void
    {
        $user = $this->loginAsStaffLeader();

        $reportIds = collect(range(1, 2))->map(
            fn (int $i): int => (int) DB::table('reports')->insertGetId([
                'addedby' => $user->id,
                'added' => now(),
                'reportid' => $i,
                'type' => 0,
                'reason' => 'spam',
                'dealtwith' => 0,
                'dealtby' => 0,
            ])
        )->all();

        $untouchedId = (int) DB::table('reports')->insertGetId([
            'addedby' => $user->id,
            'added' => now(),
            'reportid' => 99,
            'type' => 0,
            'reason' => 'not selected',
            'dealtwith' => 0,
            'dealtby' => 0,
        ]);

        $response = $this->callTakeupdate(['delreport' => $reportIds, 'setdealt' => 1]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/reports', $response->getTargetUrl());
        foreach ($reportIds as $id) {
            $this->assertDatabaseHas('reports', ['id' => $id, 'dealtwith' => 1, 'dealtby' => $user->id]);
        }
        $this->assertDatabaseHas('reports', ['id' => $untouchedId, 'dealtwith' => 0, 'dealtby' => 0]);
    }

    public function test_takeupdate_delete_removes_reports(): void
    {
        $user = $this->loginAsStaffLeader();

        $reportId = (int) DB::table('reports')->insertGetId([
            'addedby' => $user->id,
            'added' => now(),
            'reportid' => 1,
            'type' => 0,
            'reason' => 'spam',
            'dealtwith' => 0,
            'dealtby' => 0,
        ]);

        $survivorId = (int) DB::table('reports')->insertGetId([
            'addedby' => $user->id,
            'added' => now(),
            'reportid' => 98,
            'type' => 0,
            'reason' => 'not selected either',
            'dealtwith' => 0,
            'dealtby' => 0,
        ]);

        $response = $this->callTakeupdate(['delreport' => [$reportId], 'delete' => 1]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertDatabaseMissing('reports', ['id' => $reportId]);
        $this->assertDatabaseHas('reports', ['id' => $survivorId]);
    }

    public function test_takeupdate_setdealt_invalidates_new_report_cache(): void
    {
        /** @var NexusCache&MockInterface $cache */
        $cache = Mockery::mock(NexusCache::class);
        $cache->shouldReceive('forget')->once()->with('staff_new_report_count', true)->andReturn(1);
        $cache->shouldReceive('forget')->never()->with('staff_report_count', true);
        app()->instance(NexusCache::class, $cache);

        $user = $this->loginAsStaffLeader();
        $reportId = (int) DB::table('reports')->insertGetId([
            'addedby' => $user->id,
            'added' => now(),
            'reportid' => 1,
            'type' => 0,
            'reason' => 'spam',
            'dealtwith' => 0,
            'dealtby' => 0,
        ]);

        $response = $this->callTakeupdate(['delreport' => [$reportId], 'setdealt' => 1]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function test_takeupdate_delete_invalidates_both_report_caches(): void
    {
        /** @var NexusCache&MockInterface $cache */
        $cache = Mockery::mock(NexusCache::class);
        $cache->shouldReceive('forget')->once()->with('staff_new_report_count', true)->andReturn(1);
        $cache->shouldReceive('forget')->once()->with('staff_report_count', true)->andReturn(1);
        app()->instance(NexusCache::class, $cache);

        $user = $this->loginAsStaffLeader();
        $reportId = (int) DB::table('reports')->insertGetId([
            'addedby' => $user->id,
            'added' => now(),
            'reportid' => 1,
            'type' => 0,
            'reason' => 'spam',
            'dealtwith' => 0,
            'dealtby' => 0,
        ]);

        $response = $this->callTakeupdate(['delreport' => [$reportId], 'delete' => 1]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }
}
