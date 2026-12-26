<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\SecureTokenServiceInterface;
use App\Enums\UserStatus;
use App\Events\UserUpdated;
use App\Models\User;
use App\Support\AuthCookie;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class EmailConfirmationConfirmTest extends EmailConfirmationTestCase
{
    public function test_confirm_aborts_with_exact_404_for_missing_user(): void
    {
        [$service] = $this->serviceWithMockedAuth();

        try {
            $service->confirm(999999, 'missing-token', '10.0.0.1');
            $this->fail('Expected confirmation of a missing user to abort.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_confirm_aborts_with_exact_404_when_token_belongs_to_another_user(): void
    {
        [$service] = $this->serviceWithMockedAuth();
        $userId = $this->insertUser(['username' => 'tokenuser', 'email' => 'token@test.com']);
        $otherUserId = $this->insertUser(['username' => 'otheruser', 'email' => 'other@test.com']);
        $token = app(SecureTokenServiceInterface::class)->generate();
        app(SecureTokenServiceInterface::class)->store('email_confirmation_tokens', $token, [
            'user_id' => $otherUserId,
            'ip' => '10.0.0.2',
        ]);

        try {
            $service->confirm($userId, $token, '10.0.0.2');
            $this->fail('Expected a token owned by another user to abort.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }

        $this->assertSame(UserStatus::PENDING->value, (int) DB::table('users')->where('id', $userId)->value('status'));
    }

    public function test_confirm_consumes_token_confirms_user_and_runs_login_side_effects(): void
    {
        Event::fake([UserUpdated::class]);
        [$service] = $this->serviceWithMockedAuth();
        $userId = $this->insertUser([
            'username' => 'confirmme',
            'email' => 'confirmme@test.com',
            'editsecret' => 'pending-edit-secret',
        ]);
        $tokenService = app(SecureTokenServiceInterface::class);
        $token = $tokenService->generate();
        $tokenService->store('email_confirmation_tokens', $token, [
            'user_id' => $userId,
            'ip' => '10.0.0.3',
        ]);
        Cache::put('user_'.$userId.'_content', 'stale-user-cache', 300);

        $user = $service->confirm($userId, $token, '10.0.0.3');

        $this->assertInstanceOf(User::class, $user);
        $this->assertSame(UserStatus::CONFIRMED->value, (int) DB::table('users')->where('id', $userId)->value('status'));
        $this->assertSame('', (string) DB::table('users')->where('id', $userId)->value('editsecret'));
        $this->assertNotNull(DB::table('email_confirmation_tokens')->where('user_id', $userId)->value('consumed_at'));
        $this->assertNotNull(Cookie::queued(AuthCookie::COOKIE_NAME));
        $this->assertNull(Cache::get('user_'.$userId.'_content'));
        Event::assertDispatched(UserUpdated::class, fn (UserUpdated $event): bool => $event->model instanceof User && (int) $event->model->id === $userId);
        Event::assertDispatchedTimes(UserUpdated::class, 2);
    }
}
