<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Enums\UserClass;
use App\Http\Controllers\CompatRedirectController;
use App\Jobs\BulkUserIncrementJob;
use App\Jobs\BulkUserMessageJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkIncrementJobTest extends SystemBulkControllerTestCase
{
    // ─── takeIncrementBulk job dispatch ────────────────────────────────────────────────

    public function test_take_increment_bulk_dispatches_increment_job(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', [
            'msg' => 'hi',
            'subject' => 'Bonus',
            'amount' => '100',
            'type' => 'seedbonus',
            'classes' => [UserClass::USER->value],
        ]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/increment-bulk?sent=1&type=seedbonus', $response->getTargetUrl());
        Queue::assertPushed(BulkUserIncrementJob::class, 1);
    }

    public function test_take_increment_bulk_tmp_invites_dispatches_message_job(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', [
            'msg' => 'hi',
            'amount' => '1',
            'type' => 'tmp_invites',
            'classes' => [UserClass::USER->value],
            'duration' => 7,
            'dry_run' => true,
        ]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/increment-bulk?sent=1&type=tmp_invites', $response->getTargetUrl());
        Queue::assertPushed(BulkUserMessageJob::class, 1);
    }

    public function test_take_increment_bulk_legacy_uri_redirects_to_rest_endpoint(): void
    {
        $controller = app(CompatRedirectController::class);
        $request = Request::create('/take-increment-bulk', 'POST', ['msg' => 'hi']);
        app()->instance('request', $request);

        $response = $controller->post($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(308, $response->getStatusCode());
        $this->assertStringContainsString('/web/system/increment-bulk', $response->getTargetUrl());
    }

    public function test_take_increment_bulk_system_sender_yields_null_actor(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $this->callTakeIncrementBulk('POST', [
            'msg' => 'hi',
            'amount' => '100',
            'type' => 'seedbonus',
            'classes' => [UserClass::USER->value],
            'sender' => 'system',
        ]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => $this->jobProp($job, 'actorId') === null
            && $this->jobProp($job, 'message')['sender'] === null);
    }

    public function test_take_increment_bulk_uploaded_type_converts_amount_to_bytes(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $this->callTakeIncrementBulk('POST', [
            'msg' => 'hi',
            'amount' => '2',
            'type' => 'uploaded',
            'classes' => [UserClass::USER->value],
        ]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => $this->jobProp($job, 'amount') === 2147483648);
    }

    public function test_take_increment_bulk_class_ids_are_positive_ints(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $this->callTakeIncrementBulk('POST', [
            'msg' => 'hi',
            'amount' => '100',
            'type' => 'seedbonus',
            'classes' => ['0', '2'],
        ]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => array_values($this->jobProp($job, 'classIds')) === [2]);
    }

    public function test_take_increment_bulk_dry_run_defaults_to_strict_false(): void
    {
        Queue::fake();
        $this->loginAsSysop();

        $this->callTakeIncrementBulk('POST', ['msg' => 'hi', 'amount' => '100', 'type' => 'seedbonus', 'classes' => [UserClass::USER->value]]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => $this->jobProp($job, 'dryRun') === false);
    }

    public function test_take_increment_bulk_user_sender_message_has_sender_key(): void
    {
        Queue::fake();
        $user = $this->loginAsSysop();

        $this->callTakeIncrementBulk('POST', [
            'msg' => 'hi',
            'amount' => '100',
            'type' => 'seedbonus',
            'classes' => [UserClass::USER->value],
        ]);

        Queue::assertPushed(BulkUserIncrementJob::class, fn (BulkUserIncrementJob $job): bool => array_key_exists('sender', $this->jobProp($job, 'message'))
            && $this->jobProp($job, 'message')['sender'] === $user->id);
    }
}
