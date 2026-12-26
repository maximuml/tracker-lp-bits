<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Models\Post;
use App\Models\Topic;
use App\Policies\TopicPolicy;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Mockery;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumReplyPostingTest extends ForumServiceTestCase
{
    public function test_handle_post_reply_aborts_when_topic_not_found(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('topicExists')->with(999)->andReturn(null);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'reply',
            'id' => 999,
            'body' => 'Test body',
        ]);

        $this->assertValidationError($request, 'topicid', (string) __('forums.std_bad_topic_id'));
    }

    public function test_handle_post_reply_outputs_error_when_topic_locked(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);
        $this->topicRepo->shouldReceive('topicExists')->with(1)->andReturn(1);
        // W1-04: locked-topic check now uses Topic model + TopicPolicy
        $this->topicRepo->shouldReceive('getTopic')->with(1)->andReturn(Topic::factory()->make(['id' => 1, 'locked' => true, 'forumid' => 1]));
        // Code continues after abort(die=false) to flood check and post creation
        $repo->shouldReceive('incrementForumPostCount')->with(1)->andReturn(true);
        $this->postRepo->shouldReceive('createPost')->andReturn(1);
        $this->topicRepo->shouldReceive('getTopicWithUser')->with(1)->andReturn(null);
        $this->topicRepo->shouldReceive('setTopicLastPost')->with(1, 1)->andReturn(true);
        $this->postRepo->shouldReceive('updateUserLastPost')->with(1, Mockery::any())->andReturn(true);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'reply',
            'id' => 1,
            'body' => 'Test body',
        ]);

        $output = '';
        ob_start();
        try {
            $this->callService($request);
        } catch (HttpResponseException $e) {
            $output = $e->getResponse()->getContent();
        } catch (\Throwable) {
            // May hit a later abort
        } finally {
            ob_end_clean();
        }

        $this->assertNotEmpty($output, 'Expected error output from locked topic abort()');
    }

    public function test_handle_post_reply_redirects_when_topic_locked_returns_null(): void
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $this->topicRepo->shouldReceive('topicExists')->with(1)->andReturn(1);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);
        // W1-04: locked-topic check now uses Topic model; ensure topic is not locked
        $this->topicRepo->shouldReceive('getTopic')->with(1)->andReturn(null);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'reply',
            'id' => 1,
            'body' => 'Test body',
        ]);

        $result = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/forums', $result->getTargetUrl());
    }

    public function test_handle_post_flood_check_outputs_error_when_posting_too_fast(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser([
            'last_post' => date('Y-m-d H:i:s', time() - 3),
        ]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $this->topicRepo->shouldReceive('topicExists')->with(1)->andReturn(1);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);
        // W1-04: locked-topic check now uses Topic model + TopicPolicy
        $this->topicRepo->shouldReceive('getTopic')->with(1)->andReturn(Topic::factory()->make(['id' => 1, 'locked' => false, 'forumid' => 1]));
        $repo->shouldReceive('incrementForumPostCount')->with(1)->andReturn(true);
        $this->postRepo->shouldReceive('createPost')->andReturn(1);
        $this->topicRepo->shouldReceive('getTopicWithUser')->with(1)->andReturn(null);
        $this->topicRepo->shouldReceive('setTopicLastPost')->with(1, 1)->andReturn(true);
        $this->postRepo->shouldReceive('updateUserLastPost')->with(1, Mockery::any())->andReturn(true);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'reply',
            'id' => 1,
            'body' => 'Test body',
        ]);

        $output = '';
        ob_start();
        try {
            $this->callService($request);
        } catch (HttpResponseException $e) {
            $output = $e->getResponse()->getContent();
        } catch (\Throwable) {
            // May hit a later abort
        } finally {
            ob_end_clean();
        }

        $this->assertNotEmpty($output, 'Expected flood error output from abort()');
    }

    public function test_handle_post_reply_redirects_when_create_post_fails(): void
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser();
        $this->seedSettings([
            'maxsubjectlength' => 100,
            'makepost_bonus' => 0,
        ]);
        $this->mockCache();

        $this->topicRepo->shouldReceive('topicExists')->with(1)->andReturn(1);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);
        // W1-04: locked-topic check now uses Topic model + TopicPolicy
        $this->topicRepo->shouldReceive('getTopic')->with(1)->andReturn(Topic::factory()->make(['id' => 1, 'locked' => false, 'forumid' => 1]));
        $repo->shouldReceive('incrementForumPostCount')->with(1)->andReturn(true);
        $this->postRepo->shouldReceive('createPost')->with(1, 1, Mockery::any(), Mockery::any())->andReturn(0);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'reply',
            'id' => 1,
            'body' => 'Test body',
        ]);

        $result = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/forums', $result->getTargetUrl());
    }

    public function test_handle_post_reply_success(): void
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser(['id' => 1]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();
        $this->mockMessageRepo();

        $topic = new Topic;
        $topic->locked = false;

        $this->topicRepo->shouldReceive('topicExists')->with(7)->andReturn(2);
        $this->topicRepo->shouldReceive('getTopic')->with(7)->andReturn($topic);
        $this->topicRepo->shouldReceive('setTopicLastPost')->with(7, 9)->andReturn(true);

        $repo->shouldReceive('getForumRow')->with(2)->andReturn([
            'minclassread' => 0, 'minclasswrite' => 0, 'minclasscreate' => 0,
        ]);
        $repo->shouldReceive('incrementForumPostCount')->with(2)->andReturn(true);

        $this->postRepo->shouldReceive('createPost')->with(7, 1, 'Reply body', Mockery::type('string'))->andReturn(9);
        $this->postRepo->shouldReceive('updateUserLastPost')->with(1, Mockery::type('string'))->andReturn(true);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'reply',
            'id' => 7,
            'body' => 'Reply body',
        ]);

        $response = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('topicid=7', $response->getTargetUrl());
        $this->assertStringContainsString('pid9', $response->getTargetUrl());
    }
}
