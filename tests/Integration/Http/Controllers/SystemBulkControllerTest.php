<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\DTOs\Auth\ActorContext;
use App\Enums\UserClass;
use App\Http\Controllers\SystemBulkController;
use App\Http\Requests\AmountUploadRequest;
use App\Http\Requests\IncrementBulkRequest;
use App\Http\Requests\SystemUpdateRequest;
use App\Jobs\BulkUserIncrementJob;
use App\Jobs\BulkUserMessageJob;
use App\Models\User;
use App\Support\Cache\NexusCache;
use App\Support\CurrentUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\TestCase;

/**
 * Contract tests for the sysop bulk-credit endpoint POST /web/system/amount-upload.
 * The controller had zero coverage: a flipped permission comparison or a
 * broken unit conversion would mass-credit upload to the wrong users silently.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkControllerTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        app()->bind(NexusCache::class, fn () => null);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** @param array<string, mixed> $post */
    private function makeRequest(array $post): AmountUploadRequest
    {
        $request = AmountUploadRequest::create('/web/system/amount-upload', 'POST', $post);
        app()->instance('request', $request);

        return $request;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'sender' => 'system',
            'subject' => 'bonus',
            'msg' => 'bulk credit',
            'amount' => '2',
            'clases' => [(string) UserClass::USER->value],
        ], $overrides);
    }

    private function actAsClass(int $class): User
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => $class]);
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, $class);

        return $user;
    }

    public function test_amount_upload_denies_non_sysop(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::USER->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->amountUpload($this->makeRequest($this->validPayload()));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_amount_upload_dispatches_job_with_exact_bytes_for_sysop(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->amountUpload($this->makeRequest($this->validPayload()));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        Bus::assertDispatched(
            BulkUserIncrementJob::class,
            fn (BulkUserIncrementJob $job): bool => \Closure::bind(function () use ($job): bool {
                return $job->field === 'uploaded'
                    && (float) $job->amount === 2.0 * 1073741824
                    && $job->dryRun === false
                    && $job->actorId === null;
            }, null, $job)()
        );
    }

    public function test_amount_upload_dry_run_flag_reaches_the_job(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $controller->amountUpload($this->makeRequest($this->validPayload(['dry_run' => '1'])));

        Bus::assertDispatched(
            BulkUserIncrementJob::class,
            fn (BulkUserIncrementJob $job): bool => \Closure::bind(fn (): bool => $job->dryRun === true, null, $job)()
        );
    }

    public function test_amount_upload_rejects_blank_message(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->amountUpload($this->makeRequest($this->validPayload(['msg' => '  '])));

        $this->assertInstanceOf(Response::class, $response);
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_amount_upload_rejects_non_numeric_amount(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->amountUpload($this->makeRequest($this->validPayload(['amount' => 'lots'])));

        $this->assertInstanceOf(Response::class, $response);
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_amount_upload_rejects_invalid_class_id(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->amountUpload($this->makeRequest($this->validPayload(['clases' => ['abc']])));

        $this->assertInstanceOf(Response::class, $response);
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_amount_upload_staff_sender_carries_actor_id(): void
    {
        Bus::fake();
        $user = $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $controller->amountUpload($this->makeRequest($this->validPayload(['sender' => 'staff'])));

        Bus::assertDispatched(
            BulkUserIncrementJob::class,
            fn (BulkUserIncrementJob $job): bool => \Closure::bind(fn (): bool => $job->actorId === $user->id, null, $job)()
        );
    }

    /** @param array<string, mixed>|null $user */
    private function mockCurrentUser(?array $user): void
    {
        $real = new CurrentUser;
        $real->set($user);
        app()->instance(CurrentUser::class, $real);
        $this->app->instance(
            ActorContext::class,
            $user === null
                ? $this->actor([])
                : $this->actor(array_merge(['id' => 1, 'username' => 'testuser'], $user)),
        );
    }

    private function mockCurrentUserWithDefaults(int $userId, int $class): void
    {
        $this->mockCurrentUser([
            'id' => $userId,
            'class' => $class,
            'username' => 'admin',
            'seedbonus' => 0.0,
            'uploaded' => 0,
            'downloaded' => 0,
            'invites' => 0,
            'seedtime' => 0,
            'leechtime' => 0,
            'enabled' => true,
            'status' => 1,
            'last_access' => date('Y-m-d H:i:s'),
            'added' => date('Y-m-d H:i:s'),
            'stylesheet' => 1,
            'fontsize' => '',
            'showclienterror' => false,
            'attendance_card' => 0,
            'last_home' => null,
            'passkey' => 'test',
            'auth_key' => 'test',
            'privacy' => 1,
            'noad' => false,
            'downloadpos' => true,
            'donor' => false,
            'donoruntil' => null,
            'leechwarn' => false,
            'parked' => false,
            'avatar' => '',
            'title' => '',
            'lang' => 'en',
            'seed_points' => 0,
            'seed_points_per_hour' => 0,
            'page' => 1,
            'support' => false,
            'picker' => false,
            'vip_added' => false,
            'vip_until' => null,
            'clientselect' => '',
            'last_login' => null,
            'last_pm' => null,
            'last_staffmsg' => null,
            'last_comment' => null,
            'last_post' => null,
            'lastwarned' => null,
            'last_browse' => null,
            'last_music' => null,
            'last_catchup' => null,
            'warneduntil' => null,
            'noaduntil' => null,
            'leechwarnuntil' => null,
            'gender' => '',
            'charity' => 0.0,
            'invited_by' => 0,
            'last_offer' => null,
            'forum_access' => null,
            'appendnew' => false,
            'appendpicked' => false,
            'appendsticky' => false,
            'avatars' => true,
            'bmicon' => false,
            'commentpm' => false,
            'deletepms' => false,
            'dlicon' => false,
            'forumpost' => true,
            'savepms' => false,
            'signatures' => true,
            'showcomment' => true,
            'showcomnum' => true,
            'showdescription' => true,
            'showimdb' => true,
            'showlastcom' => true,
            'showlastpost' => true,
            'shownfo' => true,
            'showsmalldescr' => true,
            'uploadpos' => true,
            'timetype' => 1,
            'editsecret' => '',
            'secret' => '',
            'passhash' => '',
            'passhash_algo' => '',
            'email' => 'admin@example.com',
        ]);
    }

    // ── systemUpdate: bulk report dealing ─────────────────────────────

    private function insertReport(int $addedBy = 1): int
    {
        static $seq = 100;
        $seq++;

        return (int) DB::table('reports')->insertGetId([
            'addedby' => $addedBy,
            'added' => date('Y-m-d H:i:s'),
            'reportid' => $seq,
            'type' => 1,
            'reason' => 'test report',
            'dealtby' => 0,
            'dealtwith' => 0,
        ]);
    }

    /** @param array<string, mixed> $post */
    private function makeUpdateRequest(array $post): SystemUpdateRequest
    {
        $request = SystemUpdateRequest::create('/web/system/update', 'POST', $post);
        app()->instance('request', $request);

        return $request;
    }

    public function test_system_update_denies_non_staff(): void
    {
        $this->actAsClass(UserClass::USER->value);
        $reportId = $this->insertReport();

        $controller = app(SystemBulkController::class);
        $response = $controller->systemUpdate($this->makeUpdateRequest([
            'delreport' => [(string) $reportId],
            'setdealt' => '1',
        ]));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
        $this->assertSame(0, (int) DB::table('reports')->where('id', $reportId)->value('dealtwith'));
    }

    public function test_system_update_rejects_empty_selection(): void
    {
        $user = $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->systemUpdate($this->makeUpdateRequest(['delreport' => []]));

        $this->assertInstanceOf(Response::class, $response);
    }

    public function test_system_update_setdealt_marks_only_selected_reports(): void
    {
        $user = $this->actAsClass(UserClass::SYSOP->value);
        $selected = $this->insertReport();
        $untouched = $this->insertReport();

        $controller = app(SystemBulkController::class);
        $controller->systemUpdate($this->makeUpdateRequest([
            'delreport' => [(string) $selected],
            'setdealt' => '1',
        ]));

        $row = DB::table('reports')->where('id', $selected)->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->dealtwith);
        $this->assertSame($user->id, (int) $row->dealtby);
        $this->assertSame(0, (int) DB::table('reports')->where('id', $untouched)->value('dealtwith'));
    }

    public function test_system_update_delete_removes_only_selected_reports(): void
    {
        $this->actAsClass(UserClass::SYSOP->value);
        $selected = $this->insertReport();
        $untouched = $this->insertReport();

        $controller = app(SystemBulkController::class);
        $controller->systemUpdate($this->makeUpdateRequest([
            'delreport' => [(string) $selected],
            'delete' => '1',
        ]));

        $this->assertNull(DB::table('reports')->where('id', $selected)->first());
        $this->assertNotNull(DB::table('reports')->where('id', $untouched)->first());
    }

    public function test_system_update_non_numeric_ids_are_filtered_out(): void
    {
        $this->actAsClass(UserClass::SYSOP->value);
        $reportId = $this->insertReport();

        $controller = app(SystemBulkController::class);
        // 'abc' is filtered by is_numeric; the real id survives
        $controller->systemUpdate($this->makeUpdateRequest([
            'delreport' => ['abc', (string) $reportId],
            'delete' => '1',
        ]));

        $this->assertNull(DB::table('reports')->where('id', $reportId)->first());
    }

    // --- incrementBulkSend (POST /web/system/increment-bulk) ---

    /** @param array<string, mixed> $post */
    private function makeIncrementRequest(array $post): IncrementBulkRequest
    {
        $request = IncrementBulkRequest::create('/web/system/increment-bulk', 'POST', $post);
        app()->instance('request', $request);

        return $request;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validIncrementPayload(array $overrides = []): array
    {
        return array_merge([
            'sender' => 'system',
            'subject' => 'bonus drop',
            'msg' => 'mass credit',
            'amount' => '100',
            'type' => 'seedbonus',
            'classes' => [(string) UserClass::USER->value],
        ], $overrides);
    }

    public function test_increment_bulk_denies_non_sysop(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::USER->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->incrementBulkSend($this->makeIncrementRequest($this->validIncrementPayload()));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_increment_bulk_bonus_amount_passes_as_plain_int(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->incrementBulkSend($this->makeIncrementRequest($this->validIncrementPayload()));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        Bus::assertDispatched(
            BulkUserIncrementJob::class,
            fn (BulkUserIncrementJob $job): bool => \Closure::bind(function () use ($job): bool {
                return $job->field === 'seedbonus'
                    && (float) $job->amount === 100.0
                    && $job->amount < 1000;
            }, null, $job)()
        );
    }

    public function test_increment_bulk_uploaded_converts_gb_to_bytes(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->incrementBulkSend($this->makeIncrementRequest($this->validIncrementPayload([
            'type' => 'uploaded',
            'amount' => '2',
        ])));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        Bus::assertDispatched(
            BulkUserIncrementJob::class,
            fn (BulkUserIncrementJob $job): bool => \Closure::bind(function () use ($job): bool {
                return $job->field === 'uploaded'
                    && (float) $job->amount === 2.0 * 1073741824;
            }, null, $job)()
        );
    }

    public function test_increment_bulk_rejects_invalid_type(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->incrementBulkSend($this->makeIncrementRequest($this->validIncrementPayload(['type' => 'password'])));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid type', (string) $response->getContent());
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_increment_bulk_rejects_non_numeric_amount(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->incrementBulkSend($this->makeIncrementRequest($this->validIncrementPayload(['amount' => 'lots'])));

        $this->assertInstanceOf(Response::class, $response);
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_increment_bulk_rejects_empty_class_selection(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->incrementBulkSend($this->makeIncrementRequest($this->validIncrementPayload(['classes' => []])));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('No valid filter', (string) $response->getContent());
        Bus::assertNotDispatched(BulkUserIncrementJob::class);
    }

    public function test_increment_bulk_tmp_invites_requires_positive_duration(): void
    {
        Bus::fake();
        $this->actAsClass(UserClass::SYSOP->value);

        $controller = app(SystemBulkController::class);
        $response = $controller->incrementBulkSend($this->makeIncrementRequest($this->validIncrementPayload([
            'type' => 'tmp_invites',
            'duration' => '0',
        ])));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid duration', (string) $response->getContent());
        Bus::assertNotDispatched(BulkUserMessageJob::class);
    }
}
