<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\DTOs\Auth\ActorContext;
use App\Repositories\MailboxRepository;
use App\Repositories\MessageRepository;
use App\Services\MessagePageService;
use App\Support\Cache\NexusCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\Concerns\SeedsLegacySettings;
use Tests\TestCase;

/**
 * Unit tests for MessagePageService.
 *
 * Covers build() routing for viewmailbox (inbox, sentbox, custom),
 * viewmessage (valid, invalid id, nonexistent), forward (valid,
 * nonexistent), editmailboxes (with and without boxes), and unknown
 * action defaulting to viewmailbox.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class MessagePageServiceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;
    use SeedsLegacySettings;

    private int $initialObLevel;

    private MessagePageService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initialObLevel = ob_get_level();

        Redis::connection()->flushdb();
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('messages')->delete();
        DB::table('pmboxes')->delete();
        DB::table('users')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        $this->mockCache();
        $this->service = $this->buildService();
    }

    private function buildService(): MessagePageService
    {
        return new MessagePageService(
            $this->app->make(MessageRepository::class),
            $this->app->make(MailboxRepository::class),
            $this->app->make(ActorContext::class),
            $this->app->make(NexusCache::class),
        );
    }

    protected function tearDown(): void
    {
        while (ob_get_level() > $this->initialObLevel) {
            ob_end_clean();
        }
        Mockery::close();
        parent::tearDown();
    }

    private function mockCache(): void
    {
        $cache = Mockery::mock(NexusCache::class);
        $cache->shouldIgnoreMissing();
        $cache->shouldReceive('get')->andReturn(false);
        $cache->shouldReceive('forget')->andReturn(true);
        $this->app->instance(NexusCache::class, $cache);
    }

    /** @param array<string, mixed> $overrides */
    private function createUser(array $overrides = []): int
    {
        return (int) DB::table('users')->insertGetId(array_merge([
            'username' => 'user_'.uniqid(),
            'email' => 'user_'.uniqid().'@test.com',
            'passhash' => 'hash',
            'secret' => 'secret',
            'passkey' => str_pad((string) mt_rand(1, 999999), 32, '0'),
            'class' => 1,
            'added' => now()->toDateTimeString(),
            'last_access' => now()->toDateTimeString(),
            'status' => 1,
            'enabled' => 1,
            'parked' => 0,
            'downloadpos' => 1,
            'seedbonus' => 100.0,
            'pmnum' => 20,
        ], $overrides));
    }

    /** @param array<string, mixed> $data */
    private function insertMessage(array $data): int
    {
        $merged = array_merge([
            'sender' => null,
            'receiver' => 1,
            'added' => now()->toDateTimeString(),
            'subject' => 'Test subject',
            'msg' => 'Test message body',
            'location' => 1,
            'unread' => 1,
            'saved' => 0,
        ], $data);

        // sender=0 (system) violates the FK constraint; use null instead
        if (($merged['sender'] ?? null) === 0) {
            $merged['sender'] = null;
        }

        return (int) DB::table('messages')->insertGetId($merged);
    }

    private function insertPmBox(int $userId, int $boxNumber, string $name): int
    {
        return (int) DB::table('pmboxes')->insertGetId([
            'userid' => $userId,
            'boxnumber' => $boxNumber,
            'name' => $name,
        ]);
    }

    /** @param array<string, mixed> $userData */
    private function authenticatedUser(array $userData = []): void
    {
        $defaults = ['id' => 1, 'username' => 'testuser', 'class' => 1, 'pmnum' => 20];
        $this->app->instance(ActorContext::class, $this->actor(array_merge($defaults, $userData)));
        $this->service = $this->buildService();
    }

    private function seedSettings(): void
    {
        $this->seedTestSettings(['BASEURL' => 'example.com']);
    }

    /**
     * Call the service while suppressing E_NOTICE/E_WARNING from the
     * legacy rendering system triggered by PageResponses::abort().
     */
    private function callBuild(Request $request): mixed
    {
        set_error_handler(function (int $severity): bool {
            return true;
        }, E_NOTICE | E_WARNING | E_USER_NOTICE | E_USER_WARNING);

        try {
            return $this->service->build($request)->toArray();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Assert that calling build() with $request triggers an abort/guard.
     */
    private function assertBuildThrows(Request $request): void
    {
        $threw = false;
        try {
            $this->callBuild($request);
        } catch (\Throwable) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Expected exception was not thrown');
    }

    /**
     * Assert the guard aborts with the rendered page response — a removed
     * abort falls through to a null deref (Error), not this exception.
     */
    private function assertBuildAborts(Request $request): void
    {
        try {
            $this->callBuild($request);
            $this->fail('Expected HttpResponseException');
        } catch (HttpResponseException) {
            $this->addToAssertionCount(1);
        }
    }

    // --- build: default action (viewmailbox) ---

    public function test_build_defaults_to_viewmailbox_for_empty_action(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET');

        $data = $this->callBuild($request);

        $this->assertIsArray($data);
        $this->assertSame('viewmailbox', (string) ($data['action']));
        $this->assertArrayHasKey('viewmailbox', $data);
        $this->assertSame($userId, $data['userId']);
    }

    public function test_build_viewmailbox_inbox_returns_mailbox_data(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET', ['box' => 1]);

        $data = $this->callBuild($request);

        $this->assertArrayHasKey('viewmailbox', $data);
        $mailbox = $data['viewmailbox'];
        $this->assertSame(1, $mailbox['mailbox']);
        $this->assertSame('Inbox', (string) ($mailbox['mailboxName']));
        $this->assertSame('Sender', (string) ($mailbox['senderReceiver']));
        $this->assertFalse($mailbox['isSentBox']);
        $this->assertIsArray($mailbox['rows']);
        $this->assertFalse($mailbox['hasMessages']);
    }

    public function test_build_viewmailbox_sentbox_returns_sentbox_data(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET', ['box' => -1]);

        $data = $this->callBuild($request);

        $mailbox = $data['viewmailbox'];
        $this->assertSame(-1, $mailbox['mailbox']);
        $this->assertSame('Sentbox', (string) ($mailbox['mailboxName']));
        $this->assertSame('Receiver', (string) ($mailbox['senderReceiver']));
        $this->assertTrue($mailbox['isSentBox']);
    }

    public function test_build_viewmailbox_with_messages_returns_rows(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $this->insertMessage([
            'sender' => 0,
            'receiver' => $userId,
            'subject' => 'System message',
            'msg' => 'Hello user',
            'location' => 1,
            'unread' => 1,
        ]);

        $request = Request::create('/messages.php', 'GET', ['box' => 1]);

        $data = $this->callBuild($request);

        $mailbox = $data['viewmailbox'];
        $this->assertTrue($mailbox['hasMessages']);
        $this->assertCount(1, $mailbox['rows']);
        $this->assertSame('System', (string) $mailbox['rows'][0]['username']);
        $this->assertSame('System message', $mailbox['rows'][0]['subject']);
    }

    public function test_build_viewmailbox_uses_default_perpage_when_pmnum_absent(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId, 'pmnum' => null]);
        $this->seedSettings();

        for ($i = 0; $i < 25; $i++) {
            $this->insertMessage(['receiver' => $userId, 'subject' => "Message {$i}"]);
        }

        $request = Request::create('/messages.php', 'GET', ['box' => 1]);

        $data = $this->callBuild($request);

        $this->assertCount(20, $data['viewmailbox']['rows']);
    }

    public function test_build_viewmailbox_honors_user_pmnum(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId, 'pmnum' => '5']);
        $this->seedSettings();

        for ($i = 0; $i < 8; $i++) {
            $this->insertMessage(['receiver' => $userId, 'subject' => "Message {$i}"]);
        }

        $request = Request::create('/messages.php', 'GET', ['box' => 1]);

        $data = $this->callBuild($request);

        $this->assertCount(5, $data['viewmailbox']['rows']);
    }

    public function test_build_viewmailbox_custom_mailbox_returns_name(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();
        $this->insertPmBox($userId, 2, 'My Custom Box');

        $request = Request::create('/messages.php', 'GET', ['box' => 2]);

        $data = $this->callBuild($request);

        $mailbox = $data['viewmailbox'];
        $this->assertSame(2, $mailbox['mailbox']);
        $this->assertSame('My Custom Box', (string) ($mailbox['mailboxName']));
    }

    public function test_build_viewmailbox_invalid_custom_mailbox_throws(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        // box=99 doesn't exist for this user
        $request = Request::create('/messages.php', 'GET', ['box' => 99]);

        $this->assertBuildThrows($request);
    }

    // --- build: viewmessage ---

    public function test_build_viewmessage_returns_message_data(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $msgId = $this->insertMessage([
            'sender' => 0,
            'receiver' => $userId,
            'subject' => 'Test PM',
            'msg' => 'Hello world',
            'location' => 1,
            'unread' => 1,
        ]);

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => $msgId,
        ]);

        $data = $this->callBuild($request);

        $this->assertArrayHasKey('viewmessage', $data);
        $viewmessage = $data['viewmessage'];
        $this->assertSame($msgId, $viewmessage['pmId']);
        $this->assertSame('Test PM', (string) ($viewmessage['subject']));
        $this->assertSame('System', (string) ($viewmessage['sender']));
        $this->assertFalse($viewmessage['isSender']);
    }

    public function test_build_viewmessage_with_invalid_id_throws(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => 0,
        ]);

        $this->assertBuildThrows($request);
    }

    public function test_build_viewmessage_with_nonexistent_message_throws(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => 99999,
        ]);

        $this->assertBuildThrows($request);
    }

    public function test_build_viewmessage_marks_message_as_read(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $msgId = $this->insertMessage([
            'sender' => 0,
            'receiver' => $userId,
            'subject' => 'Unread PM',
            'msg' => 'Hello',
            'location' => 1,
            'unread' => 1,
        ]);

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => $msgId,
        ]);

        $this->callBuild($request);

        $unread = DB::table('messages')->where('id', $msgId)->value('unread');
        $this->assertSame(0, (int) $unread);
    }

    public function test_viewmessage_caches_formatted_body_under_fmt_pm_key(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $msgId = $this->insertMessage([
            'sender' => 0,
            'receiver' => $userId,
            'subject' => 'Cached PM',
            'msg' => 'Hello cache',
            'location' => 1,
            'unread' => 1,
        ]);

        $expectedKey = 'fmt_pm_'.md5('Hello cache').'_s';
        $cache = Mockery::mock(NexusCache::class);
        $cache->shouldIgnoreMissing();
        $cache->shouldReceive('get')->andReturn(false);
        $cache->shouldReceive('put')
            ->with($expectedKey, Mockery::type('string'), 86400)
            ->once();
        $this->app->instance(NexusCache::class, $cache);

        $service = new MessagePageService(
            $this->app->make(MessageRepository::class),
            $this->app->make(MailboxRepository::class),
            $this->app->make(ActorContext::class),
            $cache,
        );

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => $msgId,
        ]);

        set_error_handler(function (int $severity): bool {
            return true;
        }, E_NOTICE | E_WARNING | E_USER_NOTICE | E_USER_WARNING);
        try {
            $data = $service->build($request)->toArray();
        } finally {
            restore_error_handler();
        }

        $this->assertArrayHasKey('viewmessage', $data);
    }

    // --- build: forward ---

    public function test_build_forward_returns_forward_data(): void
    {
        $userId = $this->createUser();
        $senderId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $msgId = $this->insertMessage([
            'sender' => $senderId,
            'receiver' => $userId,
            'subject' => 'Forward me',
            'msg' => 'Forward this message',
            'location' => 1,
            'unread' => 0,
            'saved' => 0,
        ]);

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'forward',
            'id' => $msgId,
        ]);

        $data = $this->callBuild($request);

        $this->assertArrayHasKey('forward', $data);
        $forward = $data['forward'];
        $this->assertSame($msgId, $forward['pmId']);
        $this->assertStringContainsString('Fwd:', (string) $forward['subject']);
        $this->assertStringContainsString('Forward this message', (string) $forward['body']);
    }

    public function test_build_forward_escapes_html_in_original_message(): void
    {
        $userId = $this->createUser();
        $senderId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $msgId = $this->insertMessage([
            'sender' => $senderId,
            'receiver' => $userId,
            'subject' => 'xss',
            'msg' => 'hi<script>alert(1)</script>bye',
            'location' => 1,
            'unread' => 0,
            'saved' => 0,
        ]);

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'forward',
            'id' => $msgId,
        ]);

        $data = $this->callBuild($request);

        $body = (string) $data['forward']['body'];
        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
    }

    public function test_build_forward_with_nonexistent_message_throws(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET', [
            'action' => 'forward',
            'id' => 99999,
        ]);

        $this->assertBuildAborts($request);
    }

    // --- build: editmailboxes ---

    public function test_build_editmailboxes_returns_boxes(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();
        $this->insertPmBox($userId, 2, 'Work');
        $this->insertPmBox($userId, 3, 'Personal');

        $request = Request::create('/messages.php', 'GET', ['action' => 'editmailboxes']);

        $data = $this->callBuild($request);

        $this->assertArrayHasKey('editmailboxes', $data);
        $editmailboxes = $data['editmailboxes'];
        $this->assertTrue($editmailboxes['hasBoxes']);
        $this->assertCount(2, $editmailboxes['boxes']);
        $this->assertSame('Work', $editmailboxes['boxes'][0]['name']);
        $this->assertSame('Personal', $editmailboxes['boxes'][1]['name']);
    }

    public function test_build_editmailboxes_empty_when_no_boxes(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET', ['action' => 'editmailboxes']);

        $data = $this->callBuild($request);

        $editmailboxes = $data['editmailboxes'];
        $this->assertFalse($editmailboxes['hasBoxes']);
        $this->assertSame([], $editmailboxes['boxes']);
    }

    // --- build: unknown action defaults to viewmailbox ---

    public function test_build_unknown_action_defaults_to_viewmailbox(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET', ['action' => 'unknown_action']);

        $data = $this->callBuild($request);

        $this->assertSame('viewmailbox', (string) ($data['action']));
        $this->assertArrayHasKey('viewmailbox', $data);
    }

    // --- build: data structure ---

    public function test_build_returns_required_top_level_keys(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $request = Request::create('/messages.php', 'GET');

        $data = $this->callBuild($request);

        $this->assertArrayHasKey('curUser', $data);
        $this->assertArrayHasKey('userId', $data);
        $this->assertArrayHasKey('action', $data);
        $this->assertArrayHasKey('baseUrl', $data);
        $this->assertArrayHasKey('contentWidth', $data);
    }

    public function test_build_viewmailbox_jump_to_boxes_pin_inbox_then_sentbox(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();

        $data = $this->callBuild(Request::create('/messages.php', 'GET', ['box' => 1]));

        $options = $data['viewmailbox']['jumpToBoxes'];
        $this->assertSame(1, $options[0]->value);
        $this->assertSame((string) __('messages.select_inbox'), $options[0]->label);
        $this->assertTrue($options[0]->selected);
        $this->assertSame(-1, $options[1]->value);
        $this->assertSame((string) __('messages.select_sentbox'), $options[1]->label);
        $this->assertFalse($options[1]->selected);
    }

    public function test_jump_to_boxes_include_custom_mailboxes(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();
        $this->insertPmBox($userId, 2, 'Work');

        /** @var array{viewmailbox: array{jumpToBoxes: list<\App\ViewModels\Message\MessageBoxOption>}} $data */
        $data = $this->callBuild(Request::create('/messages.php', 'GET'));

        $options = $data['viewmailbox']['jumpToBoxes'];
        $this->assertCount(3, $options);
        $this->assertSame(2, $options[2]->value);
        $this->assertSame('Work', (string) $options[2]->label);
    }

    public function test_viewmessage_move_boxes_include_custom_mailboxes(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId]);
        $this->seedSettings();
        $this->insertPmBox($userId, 2, 'Work');

        $msgId = $this->insertMessage([
            'sender' => 0,
            'receiver' => $userId,
            'subject' => 'Test PM',
            'msg' => 'Hello world',
            'location' => 1,
            'unread' => 1,
        ]);

        /** @var array{viewmessage: array{moveBoxes: list<\App\ViewModels\Message\MessageBoxOption>}} $data */
        $data = $this->callBuild(Request::create('/messages.php', 'GET', [
            'action' => 'viewmessage',
            'id' => $msgId,
        ]));

        $moveBoxes = $data['viewmessage']['moveBoxes'];
        $this->assertCount(1, $moveBoxes);
        $this->assertSame(2, $moveBoxes[0]->value);
        $this->assertSame('Work', (string) $moveBoxes[0]->label);
    }

    public function test_pager_href_includes_unread_param_when_filtering(): void
    {
        $userId = $this->createUser();
        $this->authenticatedUser(['id' => $userId, 'pmnum' => '1']);
        $this->seedSettings();

        for ($i = 0; $i < 2; $i++) {
            $this->insertMessage(['receiver' => $userId, 'subject' => "Message {$i}", 'unread' => 1]);
        }

        /** @var array{viewmailbox: array{pagertop: mixed, pagerbottom: mixed, pager: mixed}} $data */
        $data = $this->callBuild(Request::create('/messages.php', 'GET', [
            'box' => 1,
            'unread' => 'yes',
        ]));

        $mailbox = $data['viewmailbox'];
        $pagerHtml = (string) json_encode([$mailbox['pagertop'], $mailbox['pagerbottom'], $mailbox['pager']]);
        $this->assertStringContainsString('&unread=yes', $pagerHtml);
    }
}
