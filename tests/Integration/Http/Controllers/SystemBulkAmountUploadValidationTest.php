<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Enums\UserClass;
use App\Models\User;
use Illuminate\Http\Response;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkAmountUploadValidationTest extends SystemBulkControllerTestCase
{
    // ─── takeamountupload validation ────────────────────────────────────────────────

    public function test_takeamountupload_denies_non_sysop(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::MODERATOR->value)->create();
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::MODERATOR->value);

        $response = $this->callTakeAmountUpload('POST', ['msg' => 'hi', 'amount' => '1', 'clases' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Permission denied', (string) $response->getContent());
    }

    public function test_takeamountupload_rejects_blank_fields(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeAmountUpload('POST', ['msg' => '', 'amount' => '1', 'clases' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('leave any fields blank', (string) $response->getContent());
    }

    public function test_takeamountupload_rejects_non_numeric_amount(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeAmountUpload('POST', ['msg' => 'hi', 'amount' => 'abc', 'clases' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('amount must be numeric', (string) $response->getContent());
    }

    public function test_takeamountupload_rejects_invalid_class(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeAmountUpload('POST', ['msg' => 'hi', 'amount' => '1', 'clases' => ['abc']]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid Class', (string) $response->getContent());
    }

    public function test_takeamountupload_whitespace_only_msg_is_blank_error(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeAmountUpload('POST', ['msg' => '   ', 'amount' => '1', 'clases' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('leave any fields blank', (string) $response->getContent());
    }

    public function test_takeamountupload_empty_amount_is_blank_error(): void
    {
        $this->loginAsSysop();

        $response = $this->callTakeAmountUpload('POST', ['msg' => 'hi', 'amount' => '', 'clases' => [1]]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('leave any fields blank', (string) $response->getContent());
    }
}
