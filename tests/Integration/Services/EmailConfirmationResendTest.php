<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\SecureTokenServiceInterface;
use App\Exceptions\AuthenticationException;
use App\Jobs\SendLegacyMail;
use App\Support\Config\SiteConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class EmailConfirmationResendTest extends EmailConfirmationTestCase
{
    public function test_resend_treats_whitespace_only_email_as_blank(): void
    {
        $this->enableEmailVerification();
        [$service, $authService] = $this->serviceWithMockedAuth();
        $authService->shouldReceive('assertNotBanned')->with('10.1.0.1')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturnFalse();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage((string) __('confirm_resend.std_fields_blank'));

        $service->resendConfirmation(['email' => " \t\n"], '10.1.0.1', 'en');
    }

    public function test_successful_resend_rotates_tokens_increments_limit_and_queues_exact_mail(): void
    {
        $this->enableEmailVerification();
        Queue::fake();
        [$service, $authService] = $this->serviceWithMockedAuth();
        $authService->shouldReceive('assertNotBanned')->with('10.1.0.2')->once();
        $authService->shouldReceive('isCaptchaEnabled')->once()->andReturnFalse();
        $userId = $this->insertUser(['username' => 'resendme', 'email' => 'resendme@test.com']);
        $tokenService = app(SecureTokenServiceInterface::class);
        $oldToken = $tokenService->generate();
        $tokenService->store('email_confirmation_tokens', $oldToken, [
            'user_id' => $userId,
            'ip' => '10.1.0.2',
        ]);

        $redirect = $service->resendConfirmation(['email' => ' resendme@test.com '], '10.1.0.2', 'en');

        $this->assertSame('/web/ok?type=signup&email='.rawurlencode('resendme@test.com'), $redirect);
        $this->assertSame(1, (int) Cache::get('confirm_resend_rate:10.1.0.2'));
        $rows = DB::table('email_confirmation_tokens')->where('user_id', $userId)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $oldRow = $rows[0] ?? null;
        $newRow = $rows[1] ?? null;
        $this->assertNotNull($oldRow);
        $this->assertNotNull($newRow);
        $this->assertSame(1, (int) $oldRow->revoked);
        $this->assertSame(0, (int) $newRow->revoked);
        $this->assertNotNull($newRow->expires_at);
        $this->assertSame('10.1.0.2', $newRow->ip);

        $siteName = SiteConfig::current()->basic->siteName();
        Queue::assertPushed(SendLegacyMail::class, function (SendLegacyMail $job) use ($userId, $siteName): bool {
            $urlPattern = '/\/confirm\?id='.$userId.'(?:&|&amp;)secret=[a-f0-9]{64}/';

            return $job->to === 'resendme@test.com'
                && $job->subject === $siteName.((string) __('confirm_resend.mail_title'))
                && preg_match($urlPattern, $job->body) === 1
                && str_contains($job->body, '/confirm_resend')
                && $job->type === 'signup'
                && $job->multiple === false
                && $job->multipleMail === ''
                && $job->hdrEncoding === 'UTF-8';
        });
    }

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
