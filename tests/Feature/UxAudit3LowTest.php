<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\PasswordSetup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * UX-audit-3 lows: input-validation failures redirect back with errors
 * instead of destroying context with a full-page abort (№9), and the
 * password thresholds the client-side check uses are server-rendered (№15).
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class UxAudit3LowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_report_with_empty_reason_redirects_back_with_errors(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();
        /** @var User $reported */
        $reported = User::factory()->create();

        $response = $this->withNexusCookie($user)
            ->from('/web/report?user='.$reported->id)
            ->post('/web/reports/create', [
                'takeuser' => $reported->id,
                'reason' => '',
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('reason');
        $this->assertNotSame(400, $response->getStatusCode());
    }

    public function test_signup_form_carries_server_password_thresholds(): void
    {
        $page = $this->get('/signup');

        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-min-length="'.PasswordSetup::MIN_PASSWORD_LENGTH.'"', $html);
        $this->assertStringContainsString('data-max-length="'.PasswordSetup::MAX_PASSWORD_LENGTH.'"', $html);
    }
}
