<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Enums\UserClass;
use App\Models\User;
use Illuminate\Http\Response;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkIncrementValidationTest extends SystemBulkControllerTestCase
{
    // ─── takeIncrementBulk validation ────────────────────────────────────────────────

    public function test_take_increment_bulk_rejects_get(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('GET');

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_take_increment_bulk_denies_non_sysop(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::ADMINISTRATOR->value)->create();
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::ADMINISTRATOR->value);

        $response = $this->callTakeIncrementBulk('POST', ['msg' => 'hi', 'amount' => '1', 'type' => 'seedbonus', 'classes' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_take_increment_bulk_rejects_blank_fields(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', ['msg' => '', 'amount' => '1', 'type' => 'seedbonus', 'classes' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('leave any fields blank', (string) $response->getContent());
    }

    public function test_take_increment_bulk_rejects_invalid_type(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', ['msg' => 'hi', 'amount' => '1', 'type' => 'bogus', 'classes' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid type', (string) $response->getContent());
    }

    public function test_take_increment_bulk_rejects_empty_classes(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', ['msg' => 'hi', 'amount' => '1', 'type' => 'seedbonus', 'classes' => []]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('No valid filter', (string) $response->getContent());
    }

    public function test_take_increment_bulk_tmp_invites_requires_duration(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', [
            'msg' => 'hi',
            'amount' => '1',
            'type' => 'tmp_invites',
            'classes' => [1],
            'duration' => 0,
        ]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid duration', (string) $response->getContent());
    }

    public function test_take_increment_bulk_empty_amount_is_blank_error(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', ['msg' => 'hi', 'amount' => '', 'type' => 'seedbonus', 'classes' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('leave any fields blank', (string) $response->getContent());
    }

    public function test_take_increment_bulk_missing_amount_is_blank_error(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeIncrementBulk('POST', ['msg' => 'hi', 'type' => 'seedbonus', 'classes' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('leave any fields blank', (string) $response->getContent());
    }
}
