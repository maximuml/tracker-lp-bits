<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Services\ForumModerationService;
use App\Services\ForumService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Tests\Attributes\TestCategory;
use Tests\Support\FakeForumModerationService;
use Tests\Support\FakeForumPostingService;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumServiceTest extends ForumServiceTestCase
{
    // ─── legacy() action router ───────────────────────────────────────

    public function test_legacy_returns_empty_array_for_unknown_action(): void
    {
        $request = Request::create('/forums.php', 'POST', ['action' => 'unknown']);

        $this->assertSame([], $this->dispatch($request));
    }

    public function test_legacy_returns_empty_array_for_empty_action(): void
    {
        $request = Request::create('/forums.php', 'GET');

        $this->assertSame([], $this->dispatch($request));
    }

    public function test_legacy_returns_empty_array_for_read_only_action(): void
    {
        $request = Request::create('/forums.php', 'GET', ['action' => 'viewforum']);

        $this->assertSame([], $this->dispatch($request));
    }

    public function test_legacy_routes_post_action(): void
    {
        $moderation = new FakeForumModerationService;
        $posting = new FakeForumPostingService;
        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'Test',
            'body' => 'Body',
        ]);

        $result = $this->dispatch($request, $moderation, $posting);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame(1, $posting->handlePostCalls());
        $this->assertSame($request, $posting->lastRequest());
        $this->assertSame([], $moderation->calls());
    }

    public function test_legacy_routes_movetopic_action(): void
    {
        $this->assertModerationRoute('moveTopic', Request::create('/forums.php', 'POST', [
            'action' => 'movetopic',
            'forumid' => 2,
            'topicid' => 1,
        ]));
    }

    public function test_legacy_routes_deletetopic_action(): void
    {
        $this->assertModerationRoute('deleteTopic', Request::create('/forums.php', 'GET', [
            'action' => 'deletetopic',
            'topicid' => 1,
        ]));
    }

    public function test_legacy_routes_deletepost_action(): void
    {
        $this->assertModerationRoute('deletePost', Request::create('/forums.php', 'GET', [
            'action' => 'deletepost',
            'postid' => 1,
        ]));
    }

    public function test_moderation_entrypoints_are_public(): void
    {
        foreach (['moveTopic', 'deletePost', 'deleteTopic', 'setLocked', 'highlightTopic', 'setSticky'] as $method) {
            $this->assertTrue((new \ReflectionMethod(ForumModerationService::class, $method))->isPublic(), "$method must stay public");
        }
    }

    public function test_legacy_routes_setlocked_action(): void
    {
        $this->assertModerationRoute('setLocked', Request::create('/forums.php', 'POST', [
            'action' => 'setlocked',
            'topicid' => 1,
            'locked' => 1,
        ]));
    }

    public function test_legacy_routes_hltopic_action(): void
    {
        $this->assertModerationRoute('highlightTopic', Request::create('/forums.php?action=hltopic&topicid=1', 'POST', [
            'color' => 1,
        ]));
    }

    public function test_legacy_routes_setsticky_action(): void
    {
        $this->assertModerationRoute('setSticky', Request::create('/forums.php', 'POST', [
            'action' => 'setsticky',
            'topicid' => 1,
            'sticky' => 'yes',
        ]));
    }

    private function assertModerationRoute(string $method, Request $request): void
    {
        $moderation = new FakeForumModerationService;
        $posting = new FakeForumPostingService;

        $result = $this->dispatch($request, $moderation, $posting);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame([$method], $moderation->calls());
        $this->assertSame(0, $posting->handlePostCalls());
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function dispatch(
        Request $request,
        ?FakeForumModerationService $moderation = null,
        ?FakeForumPostingService $posting = null,
    ): array|RedirectResponse {
        return (new ForumService(
            $moderation ?? new FakeForumModerationService,
            $posting ?? new FakeForumPostingService,
        ))->legacy($request);
    }
}
