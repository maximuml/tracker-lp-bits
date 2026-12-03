<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\ForumModerationServiceInterface;
use App\Contracts\ForumPostingServiceInterface;
use App\Models\Topic;
use App\Models\User;
use App\Policies\TopicPolicy;
use App\Services\ForumModerationService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Tests\Attributes\TestCategory;
use Tests\Support\FakeForumPostingService;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumServiceModerationTest extends ForumServiceTestCase
{
    protected function moderationService(): ForumModerationServiceInterface
    {
        return $this->app->make(ForumModerationService::class);
    }

    protected function postingService(): ForumPostingServiceInterface
    {
        return new FakeForumPostingService;
    }

    // ─── handleDeleteTopic ────────────────────────────────────────────

    public function test_delete_topic_redirects_when_topic_not_found(): void
    {
        $repo = $this->mockForumRepo();
        $this->unauthenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $repo->shouldReceive('getTopicForumAndUser')->with(999)->andReturn(null);

        $request = Request::create('/forums.php', 'GET', [
            'action' => 'deletetopic',
            'topicid' => 999,
        ]);

        $result = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/forums', $result->getTargetUrl());
    }

    public function test_delete_topic_permission_denied_for_unauthenticated(): void
    {
        $repo = $this->mockForumRepo();
        $this->unauthenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        // W1-04: handleDeleteTopic now uses Topic model instead of repo
        /** @var Topic $topic */
        $topic = Topic::factory()->create();
        $this->topicRepo->shouldReceive('getTopic')->andReturn($topic);
        $this->postRepo->shouldReceive('countTopicPosts')->with($topic->id)->andReturn(0);

        $request = Request::create('/forums.php', 'GET', [
            'action' => 'deletetopic',
            'topicid' => (string) $topic->id,
        ]);

        // 'Permission denied!' distinguishes the policy-deny abort from the
        // downstream sure-check confirm abort that a removed deny falls into.
        $this->assertAbortContent($request, 'Permission denied!');
    }

    // ─── handleDeletePost ─────────────────────────────────────────────

    public function test_delete_post_aborts_when_post_missing(): void
    {
        $this->mockForumRepo();
        $this->unauthenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'GET', [
            'action' => 'deletepost',
            'postid' => 1,
        ]);

        $this->assertAbortContent($request, (string) __('forums.std_post_not_found'));
    }

    // ─── handleMoveTopic ──────────────────────────────────────────────

    public function test_move_topic_aborts_when_topic_missing(): void
    {
        $this->mockForumRepo();
        $this->unauthenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'movetopic',
            'forumid' => 2,
            'topicid' => 1,
        ]);

        $this->assertAbortContent($request, (string) __('forums.std_topic_not_found'));
    }

    public function test_move_topic_permission_denied_with_invalid_ids(): void
    {
        $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'movetopic',
            'forumid' => 0,
            'topicid' => 0,
        ]);

        $this->assertServiceThrows($request);
    }

    // ─── handleSetLocked ──────────────────────────────────────────────

    public function test_set_locked_permission_denied_for_unauthenticated(): void
    {
        $this->mockForumRepo();
        $this->unauthenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'setlocked',
            'topicid' => 1,
            'locked' => 1,
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_set_locked_permission_denied_with_zero_topicid(): void
    {
        $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'setlocked',
            'topicid' => 0,
            'locked' => 1,
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_set_locked_aborts_when_topic_missing(): void
    {
        $this->mockForumRepo();
        // actingAsUser logs a real User into Auth — removing the null-topic
        // guard falls into TopicPolicy::lock($user, null) → TypeError, not
        // the HttpResponseException the permission-denied path produces.
        $this->actingAsUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'setlocked',
            'topicid' => 1,
            'locked' => 1,
        ]);

        $this->assertAbortContent($request, 'Permission denied!');
    }

    // ─── handleSetSticky ──────────────────────────────────────────────

    public function test_set_sticky_permission_denied_for_unauthenticated(): void
    {
        $this->mockForumRepo();
        $this->unauthenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'setsticky',
            'topicid' => 1,
            'sticky' => 'yes',
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_set_sticky_permission_denied_with_zero_topicid(): void
    {
        $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'setsticky',
            'topicid' => 0,
            'sticky' => 'yes',
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_set_sticky_aborts_when_topic_missing(): void
    {
        $this->mockForumRepo();
        // Same null-topic guard pin as setLocked — authenticated user so the
        // removed guard falls into TopicPolicy::sticky($user, null).
        $this->actingAsUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'setsticky',
            'topicid' => 1,
            'sticky' => 'yes',
        ]);

        $this->assertAbortContent($request, 'Permission denied!');
    }

    // ─── handleHighlightTopic ─────────────────────────────────────────

    public function test_highlight_topic_permission_denied_for_unauthenticated(): void
    {
        $this->mockForumRepo();
        $this->unauthenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php?action=hltopic&topicid=1', 'POST', [
            'color' => 1,
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_highlight_topic_permission_denied_with_zero_topicid(): void
    {
        $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php?action=hltopic&topicid=0', 'POST', [
            'color' => 1,
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_highlight_topic_aborts_when_topic_missing(): void
    {
        $this->mockForumRepo();
        // Same null-topic guard pin — authenticated user so the removed
        // guard falls into TopicPolicy::highlight($user, null).
        $this->actingAsUser();
        $this->seedSettings();
        $this->mockCache();

        $request = Request::create('/forums.php?action=hltopic&topicid=1', 'POST', [
            'color' => 1,
        ]);

        $this->assertAbortContent($request, 'Permission denied!');
    }
}
