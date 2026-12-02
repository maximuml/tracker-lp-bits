<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Enums\UserClass;
use App\Http\Controllers\CompatRedirectController;
use App\Http\Controllers\SystemBulkController;
use App\Http\Requests\SendInviteRequest;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkInviteValidationTest extends SystemBulkControllerTestCase
{
    // ─── takeinvite validation ────────────────────────────────────────────────

    public function test_takeinvite_redirects_guest(): void
    {
        $this->mockCurrentUser(null);

        $controller = app(CompatRedirectController::class);
        $request = Request::create('/takeinvite', 'POST');
        app()->instance('request', $request);

        $response = $controller->post($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(308, $response->getStatusCode());
        $this->assertStringContainsString('/web/invites/send', $response->getTargetUrl());
    }

    public function test_takeinvite_aborts_when_invite_system_disabled(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        $this->actingAs($user);
        $this->mockCurrentUserWithDefaults($user->id, UserClass::USER->value);

        $controller = app(SystemBulkController::class);
        $request = SendInviteRequest::create('/web/invites/send', 'POST', ['email' => 'x@example.com', 'body' => 'hi', 'hash' => 'permanent']);
        app()->instance('request', $request);

        try {
            $controller->sendInvite($request);
            $this->fail('Expected HttpResponseException for disabled invite system');
        } catch (HttpResponseException $e) {
            $this->assertStringContainsString('invite', (string) $e->getResponse()->getContent());
        }
    }

    public function test_takeinvite_rejects_blank_email(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite(['email' => '', 'body' => 'hi', 'hash' => 'permanent']);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('email', (string) $response->getContent());
    }

    public function test_takeinvite_rejects_invalid_email(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite(['email' => 'not-an-email', 'body' => 'hi', 'hash' => 'permanent']);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('email address', (string) $response->getContent());
    }

    public function test_takeinvite_rejects_blank_body(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite(['email' => 'x@example.com', 'body' => '', 'hash' => 'permanent']);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('personal message', (string) $response->getContent());
    }

    public function test_takeinvite_rejects_missing_hash(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite(['email' => 'x@example.com', 'body' => 'hi']);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('select', strtolower((string) $response->getContent()));
    }

    public function test_takeinvite_rejects_unknown_hash(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite([
            'email' => 'x@example.com',
            'body' => 'hi',
            'hash' => str_repeat('a', 32),
        ]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Hash does not exist', (string) $response->getContent());
    }

    public function test_takeinvite_blank_email_reports_exact_required_message(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite(['email' => '', 'body' => 'hi', 'hash' => 'permanent']);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('You must enter an email address!', (string) $response->getContent());
    }
}
