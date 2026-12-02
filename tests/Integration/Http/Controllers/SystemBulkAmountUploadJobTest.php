<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Enums\UserClass;
use App\Http\Controllers\CompatRedirectController;
use App\Jobs\BulkUserIncrementJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkAmountUploadJobTest extends SystemBulkControllerTestCase
{
    // ─── takeamountupload job dispatch ────────────────────────────────────────────────

    public function test_takeamountupload_dispatches_increment_job(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $response = $this->callTakeAmountUpload('POST', [
            'msg' => 'Enjoy!',
            'subject' => 'Bonus upload',
            'amount' => '2',
            'clases' => [UserClass::USER->value],
            'sender' => 'system',
        ]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/increment-bulk?sent=1&type=uploaded', $response->getTargetUrl());
        Queue::assertPushed(BulkUserIncrementJob::class, 1);
    }

    public function test_takeamountupload_legacy_uri_redirects_to_rest_endpoint(): void
    {
        $controller = app(CompatRedirectController::class);
        $request = Request::create('/takeamountupload', 'POST', ['msg' => 'hi']);
        app()->instance('request', $request);

        $response = $controller->post($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(308, $response->getStatusCode());
        $this->assertStringContainsString('/web/system/amount-upload', $response->getTargetUrl());
    }

    public function test_takeamountupload_system_sender_yields_null_actor(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $this->callTakeAmountUpload('POST', [
            'msg' => 'hi',
            'amount' => '1',
            'clases' => [UserClass::USER->value],
            'sender' => 'system',
        ]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => $this->jobProp($job, 'actorId') === null
            && $this->jobProp($job, 'message')['sender'] === null);
    }

    public function test_takeamountupload_user_sender_yields_actor_id(): void
    {
        Queue::fake();
        $user = $this->loginAsSysop();

        $this->callTakeAmountUpload('POST', [
            'msg' => 'hi',
            'amount' => '1',
            'clases' => [UserClass::USER->value],
        ]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => $this->jobProp($job, 'actorId') === $user->id
            && array_key_exists('sender', $this->jobProp($job, 'message'))
            && $this->jobProp($job, 'message')['sender'] === $user->id);
    }

    public function test_takeamountupload_dry_run_defaults_to_strict_false(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $this->callTakeAmountUpload('POST', ['msg' => 'hi', 'amount' => '1', 'clases' => [UserClass::USER->value]]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => $this->jobProp($job, 'dryRun') === false);
    }

    public function test_takeamountupload_dry_run_posted_is_strict_true(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $this->callTakeAmountUpload('POST', ['msg' => 'hi', 'amount' => '1', 'clases' => [UserClass::USER->value], 'dry_run' => '1']);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => $this->jobProp($job, 'dryRun') === true);
    }
}
