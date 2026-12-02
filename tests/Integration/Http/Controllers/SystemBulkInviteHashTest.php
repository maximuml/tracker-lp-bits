<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Jobs\SendLegacyMail;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class SystemBulkInviteHashTest extends SystemBulkControllerTestCase
{
    // ─── takeinvite hashes and usernames ────────────────────────────────────────────────

    public function test_takeinvite_with_existing_hash_redirects_when_smtp_disabled(): void
    {
        Queue::fake();
        $user = $this->enableInviteSystem();
        Settings::saveBatch('smtp', ['smtptype' => 'none']);
        Settings::resetCache();

        $hash = str_repeat('b', 32);
        DB::table('invites')->insert([
            'inviter' => $user->id,
            'invitee' => '',
            'hash' => $hash,
            'valid' => 1,
        ]);

        $response = $this->callTakeinvite([
            'email' => 'invitee@example.com',
            'body' => 'welcome aboard',
            'hash' => $hash,
        ]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('/web/invite?id='.$user->id.'&sent=1', $response->getTargetUrl());
        // SMTP is disabled in the test settings, so the mail is not sent and
        // the invitee is not marked on the hash.
        Queue::assertNotPushed(SendLegacyMail::class);
        $this->assertDatabaseHas('invites', ['hash' => $hash, 'invitee' => '']);
    }

    public function test_takeinvite_twelve_char_username_passes_length_check(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite([
            'email' => 'not-an-email',
            'body' => 'hi',
            'hash' => 'permanent',
            'pre_register_username' => str_repeat('a', 12),
        ]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Invalid email address', (string) $response->getContent());
    }

    public function test_takeinvite_thirteen_char_username_is_too_long(): void
    {
        $this->enableInviteSystem();

        $response = $this->callTakeinvite([
            'email' => 'x@example.com',
            'body' => 'hi',
            'hash' => 'permanent',
            'pre_register_username' => str_repeat('a', 13),
        ]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('too long', (string) $response->getContent());
    }

    public function test_takeinvite_expired_hash_is_rejected(): void
    {
        Queue::fake();
        $user = $this->enableInviteSystem();
        Settings::saveBatch('smtp', ['smtptype' => 'none']);
        Settings::resetCache();

        $hash = str_repeat('c', 32);
        DB::table('invites')->insert([
            'inviter' => $user->id,
            'invitee' => '',
            'hash' => $hash,
            'valid' => 1,
            'expired_at' => now()->subDay(),
        ]);

        $response = $this->callTakeinvite([
            'email' => 'invitee@example.com',
            'body' => 'welcome aboard',
            'hash' => $hash,
        ]);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringContainsString('Hash expired', (string) $response->getContent());
    }
}
