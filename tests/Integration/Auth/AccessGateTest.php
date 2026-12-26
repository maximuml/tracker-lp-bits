<?php

namespace Tests\Integration\Auth;

use App\Auth\AccessGate;
use App\Auth\AuthContext;
use App\Contracts\Repositories\AuthRepositoryInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Pins the registration-check gates in AccessGate: the maxusers / maxip
 * guards are boolean-flagged, so the tests assert the abort (and its
 * text) rather than the boolean branch result.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class AccessGateTest extends TestCase
{
    private AuthRepositoryInterface&MockInterface $authRepository;

    private AccessGate $gate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->authRepository = Mockery::mock(AuthRepositoryInterface::class);
        $this->gate = new AccessGate($this->authRepository);
    }

    /** @param array<string, mixed> $registration */
    private function context(array $registration = []): AuthContext
    {
        return new AuthContext(
            user: null,
            cache: null,
            ip: '10.0.0.9',
            requestUri: '/signup.php',
            requestBody: [],
            queryParams: [],
            request: [],
            cookies: [],
            maxLoginAttempts: 6,
            captchaEnabled: false,
            registration: array_merge([
                'invitesystem' => 'yes',
                'registration' => 'yes',
                'maxusers' => 100,
                'maxip' => 3,
            ], $registration),
            langFolder: 'en',
            moderatorClass: 4,
            script: 'signup',
        );
    }

    private function assertCheckAborts(string $needle, AuthContext $context): void
    {
        try {
            $this->gate->registrationCheck('normal', true, true, $context);
            $this->fail('Expected HttpResponseException');
        } catch (HttpResponseException $e) {
            $this->assertStringContainsString(e($needle), (string) $e->getResponse()->getContent());
        }
    }

    public function test_max_users_limit_aborts_when_reached(): void
    {
        // Flagged-on gate + count above the cap must abort — the mutant
        // negates the flag and skips the check entirely.
        $this->authRepository->shouldReceive('countUsers')->andReturn(150);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        $this->assertCheckAborts(
            'The current user account limit has been reached',
            $this->context(['maxusers' => 100]),
        );
    }

    public function test_max_users_under_limit_continues(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(50);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        $this->assertTrue($this->gate->registrationCheck('normal', true, true, $this->context()));
    }

    public function test_ip_limit_aborts_when_exceeded(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->with('10.0.0.9')->andReturn(5);

        $this->assertCheckAborts(
            'already being used on too many account',
            $this->context(),
        );
    }

    public function test_ip_limit_aborts_at_exact_boundary(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->with('10.0.0.9')->andReturn(3);

        $this->assertCheckAborts(
            'already being used on too many account',
            $this->context(['maxip' => 3]),
        );
    }

    public function test_ip_limit_allows_one_below_boundary(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->with('10.0.0.9')->andReturn(2);

        $this->assertTrue($this->gate->registrationCheck('normal', true, true, $this->context(['maxip' => 3])));
    }

    public function test_zero_ip_limit_means_unlimited(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->with('10.0.0.9')->andReturn(99);

        $this->assertTrue($this->gate->registrationCheck('normal', true, true, $this->context(['maxip' => 0])));
    }

    public function test_invite_type_aborts_when_invite_system_disabled(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        try {
            $this->gate->registrationCheck('invitesystem', true, true, $this->context(['invitesystem' => 'no']));
            $this->fail('Expected HttpResponseException');
        } catch (HttpResponseException $e) {
            $this->assertStringContainsString('invite', (string) $e->getResponse()->getContent());
        }
    }

    public function test_invite_type_passes_when_invite_system_enabled(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        $this->assertTrue($this->gate->registrationCheck('invitesystem', true, true, $this->context(['invitesystem' => 'yes'])));
    }

    public function test_normal_type_ignores_invite_system_setting(): void
    {
        // Kills the `$type === 'invitesystem'` flip: with 'normal' the
        // invite gate must not fire even when invites are disabled.
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        $this->assertTrue($this->gate->registrationCheck('normal', true, true, $this->context(['invitesystem' => 'no'])));
    }

    public function test_normal_type_aborts_when_registration_disabled(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        try {
            $this->gate->registrationCheck('normal', true, true, $this->context(['registration' => 'no']));
            $this->fail('Expected HttpResponseException');
        } catch (HttpResponseException $e) {
            $this->assertStringContainsString('registration', (string) $e->getResponse()->getContent());
        }
    }

    public function test_invite_type_ignores_registration_setting(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(0);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        $this->assertTrue($this->gate->registrationCheck('invitesystem', true, true, $this->context(['registration' => 'no'])));
    }

    public function test_max_users_aborts_at_exact_boundary(): void
    {
        // count == cap must abort (>= boundary): a slip to `>` would
        // let one extra account through exactly at the limit.
        $this->authRepository->shouldReceive('countUsers')->andReturn(100);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        $this->assertCheckAborts(
            'The current user account limit has been reached',
            $this->context(['maxusers' => 100]),
        );
    }

    public function test_max_users_allows_one_below_boundary(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(99);
        $this->authRepository->shouldReceive('countUsersByIp')->andReturn(0);

        $this->assertTrue($this->gate->registrationCheck('normal', true, true, $this->context(['maxusers' => 100])));
    }

    /**
     * @param  array<string, mixed>|null  $user
     */
    private function userContext(?array $user, string $script = 'index', string $uri = '/index.php'): AuthContext
    {
        return new AuthContext(
            user: $user,
            cache: null,
            ip: '10.0.0.9',
            requestUri: $uri,
            requestBody: [],
            queryParams: [],
            request: [],
            cookies: [],
            maxLoginAttempts: 6,
            captchaEnabled: false,
            registration: [],
            langFolder: 'en',
            moderatorClass: 4,
            script: $script,
        );
    }

    /**
     * Redirects surface as a 302 RedirectResponse or — when the legacy output
     * buffer is active — as a 200 js-redirect page. Both carry the target URL;
     * the gate behaviour pinned here is the URL, not the transport.
     *
     * @return array{int, string} status code and redirect target (or content)
     */
    private function catchGateResponse(callable $fn): array
    {
        try {
            $fn();
            $this->fail('Expected HttpResponseException');
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();
            if ($response instanceof RedirectResponse) {
                return [$response->getStatusCode(), $response->getTargetUrl()];
            }
            $content = (string) $response->getContent();
            if (preg_match("/window\\.location\\.href = '([^']+)'/", $content, $m)) {
                return [$response->getStatusCode(), $m[1]];
            }

            return [$response->getStatusCode(), $content];
        }
    }

    public function test_parked_user_is_aborted(): void
    {
        [$status] = $this->catchGateResponse(
            fn () => $this->gate->parked($this->userContext(['id' => 5, 'parked' => 1]))
        );
        $this->assertSame(403, $status);
    }

    public function test_unparked_user_passes_parked_gate(): void
    {
        $this->gate->parked($this->userContext(['id' => 5, 'parked' => 0]));
        $this->gate->parked($this->userContext(['id' => 5]));
        $this->addToAssertionCount(2);
    }

    public function test_guest_on_main_page_redirects_to_plain_login(): void
    {
        [$status, $target] = $this->catchGateResponse(
            fn () => $this->gate->requireLogin(true, $this->userContext(null))
        );
        $this->assertSame('/login', $target);
    }

    public function test_guest_on_non_main_page_redirects_with_returnto(): void
    {
        [$status, $target] = $this->catchGateResponse(
            fn () => $this->gate->requireLogin(false, $this->userContext(null, 'signup', '/signup.php'))
        );
        $this->assertSame('/login?returnto=signup.php', $target);
    }

    public function test_guest_ajax_gets_json_401(): void
    {
        [$status, $content] = $this->catchGateResponse(
            fn () => $this->gate->requireLogin(true, $this->userContext(null, 'ajax'))
        );
        $this->assertSame(401, $status);
        $this->assertStringContainsString('Not login!', $content);
    }

    public function test_enabled_user_passes_login_gate(): void
    {
        $this->gate->requireLogin(false, $this->userContext(['id' => 5, 'enabled' => 1]));
        $this->addToAssertionCount(1);
    }

    public function test_disabled_user_is_redirected_to_self_enable(): void
    {
        [$status, $target] = $this->catchGateResponse(
            fn () => $this->gate->requireLogin(false, $this->userContext(['id' => 5, 'enabled' => 0], 'signup'))
        );
        $this->assertSame('/web/self-enable', $target);
    }

    public function test_disabled_user_on_self_enable_script_is_exempt(): void
    {
        $this->gate->requireLogin(false, $this->userContext(['id' => 5, 'enabled' => 0], 'self-enable'));
        $this->addToAssertionCount(1);
    }

    public function test_user_without_enabled_key_is_treated_as_disabled(): void
    {
        // `enabled` absent must fail closed: the `?? false` default treats a
        // partial user row as disabled. Flipping the default to `true` would
        // let disabled accounts through the gate.
        [$status, $target] = $this->catchGateResponse(
            fn () => $this->gate->requireLogin(false, $this->userContext(['id' => 5], 'signup'))
        );
        $this->assertSame('/web/self-enable', $target);
    }

    public function test_zero_max_users_means_no_limit(): void
    {
        $this->authRepository->shouldReceive('countUsers')->andReturn(150);

        $this->assertTrue($this->gate->registrationCheck('normal', true, false, $this->context(['maxusers' => 0])));
    }
}
