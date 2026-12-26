<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Contracts\Repositories\ToolRepositoryInterface;
use App\Jobs\SendLegacyMail;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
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

        // Audit5 N35: SMTP disabled → mail never left → the page must NOT
        // claim sent=1 anymore; the failure abort is shown instead.
        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(403, $response->getStatusCode());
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

    public function test_no_mail_is_sent_when_the_quota_is_empty(): void
    {
        $user = $this->enableInviteSystem();
        $user->forceFill(['invites' => 0])->save();
        $this->fakeMailer()->shouldNotReceive('sendMail');

        $response = $this->sendPermanentInvite();

        $this->assertStringContainsString(e((string) __('takeinvite.std_no_invites_left')), (string) $response->getContent());
        $this->assertDatabaseMissing('invites', ['inviter' => $user->id]);
    }

    public function test_the_mailed_invite_already_exists_and_is_charged_once(): void
    {
        $user = $this->enableInviteSystem();
        $this->fakeMailer()->shouldReceive('sendMail')->once()->andReturnUsing(function (string $to, string $subject, string $body): bool {
            $hash = (string) DB::table('invites')->where('invitee', $to)->value('hash');
            $this->assertNotSame('', $hash);
            $this->assertStringContainsString($hash, $body);

            return true;
        });

        $this->assertInstanceOf(RedirectResponse::class, $this->sendPermanentInvite());
        $this->assertSame(4, (int) DB::table('users')->where('id', $user->id)->value('invites'));
    }

    public function test_failed_mail_returns_the_quota_and_removes_the_invite(): void
    {
        $user = $this->enableInviteSystem();
        $this->fakeMailer()->shouldReceive('sendMail')->once()->andReturn(false);

        $this->assertNotInstanceOf(RedirectResponse::class, $this->sendPermanentInvite());
        $this->assertSame(5, (int) DB::table('users')->where('id', $user->id)->value('invites'));
        $this->assertDatabaseMissing('invites', ['inviter' => $user->id]);
    }

    private function fakeMailer(): ToolRepositoryInterface&MockInterface
    {
        Settings::saveBatch('smtp', ['smtptype' => 'external']);
        Settings::resetCache();
        /** @var ToolRepositoryInterface&MockInterface $mailer */
        $mailer = app(ToolRepositoryInterface::class);

        return $mailer;
    }

    private function sendPermanentInvite(): Response|RedirectResponse
    {
        return $this->callTakeinvite(['email' => 'invitee@example.com', 'body' => 'welcome', 'hash' => 'permanent']);
    }
}
