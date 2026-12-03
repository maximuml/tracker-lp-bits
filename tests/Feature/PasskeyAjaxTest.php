<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * WebAuthn passkey ajax endpoints. create-args/get-args run server-side
 * only (no authenticator interaction), so their contracts are pinned
 * here end to end; processCreate/processGet need a real attestation
 * and stay covered by the redirect-shape tests in AjaxRestEndpointsTest.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class PasskeyAjaxTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
    }

    private function asNexusUser(User $user): static
    {
        $token = Str::random(40);

        return $this->withNexusCookie($user)
            ->withSession(['_token' => $token])
            ->withHeader('X-CSRF-TOKEN', $token);
    }

    public function test_create_args_returns_challenge_and_options(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->asNexusUser($user)
            ->post('/web/passkey/create-args', []);

        $response->assertOk();
        $response->assertJsonPath('ret', 0);
        $this->assertNotEmpty($response->json('data.challengeId'));
        $this->assertNotEmpty($response->json('data.options.publicKey.user.id'));
        $this->assertSame(
            $user->username,
            $response->json('data.options.publicKey.user.name')
        );
    }

    public function test_create_args_user_handle_matches_assertion_side_format(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->asNexusUser($user)
            ->post('/web/passkey/create-args', []);

        // processGet() validates the assertion's userHandle against
        // bin2hex((string) user_id) — the registration options must hand
        // the authenticator the same handle, or freshly registered
        // passkeys can never log in. Binary values travel in the
        // =?BINARY?B?<base64>?= envelope passkey.js decodes via atob.
        $wireHandle = (string) $response->json('data.options.publicKey.user.id');
        $this->assertMatchesRegularExpression('/^=\?BINARY\?B\?[A-Za-z0-9+\/=]+\?=$/', $wireHandle);
        $decoded = base64_decode(substr($wireHandle, 11, -2), true);
        $this->assertSame(bin2hex((string) $user->id), (string) $decoded);
    }
}
