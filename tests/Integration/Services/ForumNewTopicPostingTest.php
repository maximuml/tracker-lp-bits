<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Mockery;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumNewTopicPostingTest extends ForumServiceTestCase
{
    public function test_handle_post_new_topic_aborts_when_forum_not_found(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(999)->andReturn(false);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 999,
            'subject' => 'Test subject',
            'body' => 'Test body',
        ]);

        $this->assertValidationError($request, 'id', (string) __('forums.std_no_forum_id'));
    }

    public function test_handle_post_new_topic_aborts_when_create_topic_fails(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings([
            'maxsubjectlength' => 100,
            'starttopic_bonus' => 0,
        ]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);
        $this->topicRepo->shouldReceive('createTopic')->with(1, 1, 'Test subject')->andReturn(0);
        $repo->shouldReceive('incrementForumTopicCount')->with(1)->andReturn(true);
        $repo->shouldReceive('incrementForumPostCount')->with(1)->andReturn(true);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'Test subject',
            'body' => 'Test body',
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_handle_post_new_topic_success(): void
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser(['id' => 1]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();
        $this->mockMessageRepo();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0, 'minclasswrite' => 0, 'minclasscreate' => 0,
        ]);
        $repo->shouldReceive('incrementForumTopicCount')->with(1)->andReturn(true);
        $repo->shouldReceive('incrementForumPostCount')->with(1)->andReturn(true);

        $this->topicRepo->shouldReceive('createTopic')->with(1, 1, 'My subject')->andReturn(5);
        $this->topicRepo->shouldReceive('updateTopicFirstLastPost')->with(5, 9)->andReturn(true);

        $this->postRepo->shouldReceive('createPost')->with(5, 1, 'Body text', Mockery::type('string'))->andReturn(9);
        $this->postRepo->shouldReceive('updateUserLastPost')->with(1, Mockery::type('string'))->andReturn(true);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'My subject',
            'body' => 'Body text',
        ]);

        $response = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('topicid=5', $response->getTargetUrl());
        $this->assertStringContainsString('pid9', $response->getTargetUrl());
    }
}
