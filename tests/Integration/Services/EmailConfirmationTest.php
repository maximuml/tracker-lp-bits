<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Exceptions\AuthenticationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Attributes\TestCategory;

// Infection's --map-source-class-to-test links mutants to test files by the
// source-class name — the boundary tests for assertResendRateLimit must live
// in a file named exactly EmailConfirmationTest or CI mutation runs never
// execute them and the comparison mutants escape.
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class EmailConfirmationTest extends EmailConfirmationTestCase
{
    public function test_resend_allows_fifth_request_and_increments_counter_exactly_to_limit(): void
    {
        $this->enableEmailVerification();
        Queue::fake();
        [$service, $authService] = $this->serviceWithMockedAuth();
        $authService->shouldReceive('assertNotBanned')->with('10.1.0.3')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturnFalse();
        $this->insertUser(['username' => 'fifthuser', 'email' => 'fifth@test.com']);
        Cache::put('confirm_resend_rate:10.1.0.3', 4, 3600);

        $service->resendConfirmation(['email' => 'fifth@test.com'], '10.1.0.3', 'en');

        $this->assertSame(5, (int) Cache::get('confirm_resend_rate:10.1.0.3'));
    }

    public function test_resend_blocks_sixth_request_without_rotating_token_or_queuing_mail(): void
    {
        $this->enableEmailVerification();
        Queue::fake();
        [$service, $authService] = $this->serviceWithMockedAuth();
        $authService->shouldReceive('assertNotBanned')->with('10.1.0.4')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturnFalse();
        $userId = $this->insertUser(['username' => 'sixthuser', 'email' => 'sixth@test.com']);
        Cache::put('confirm_resend_rate:10.1.0.4', 5, 3600);

        try {
            $service->resendConfirmation(['email' => 'sixth@test.com'], '10.1.0.4', 'en');
            $this->fail('Expected the sixth resend request to be rate-limited.');
        } catch (AuthenticationException $exception) {
            $this->assertSame('Too many confirmation email requests. Please try again later.', $exception->getMessage());
        }

        // The atomic increment-first design lets the counter overshoot on
        // blocked requests — harmless, since over-limit is over-limit; the
        // old get+put pair was racy instead.
        $this->assertGreaterThanOrEqual(5, (int) Cache::get('confirm_resend_rate:10.1.0.4'));
        $this->assertSame(0, DB::table('email_confirmation_tokens')->where('user_id', $userId)->count());
        Queue::assertNothingPushed();
    }
}
