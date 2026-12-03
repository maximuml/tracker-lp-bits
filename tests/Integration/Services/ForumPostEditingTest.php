<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Models\Post;
use App\Models\Topic;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Mockery;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumPostEditingTest extends ForumServiceTestCase
{
    public function test_handle_post_edit_redirects_when_post_not_found(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $this->postLookupRepo->shouldReceive('getPostEditInfo')->with(999)->andReturn(null);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'edit',
            'id' => 999,
            'body' => 'Test body',
        ]);

        $result = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/forums', $result->getTargetUrl());
    }

    public function test_handle_post_edit_success(): void
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser(['id' => 1]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();
        $this->mockMessageRepo();

        $topic = new Topic;
        $topic->locked = false;

        $topicWithUser = new Topic;
        $topicWithUser->subject = 'Old subject';

        $post = new Post;
        $post->userid = 1;

        $postWithUser = new Post;
        $postWithUser->userid = 1;

        $this->postLookupRepo->shouldReceive('getPostEditInfo')->with(3)->andReturn([
            'topicid' => 7, 'forumid' => 2, 'is_first_post' => 1,
        ]);
        $this->postLookupRepo->shouldReceive('getPostWithUser')->with(3)->andReturn($postWithUser);
        $this->postLookupRepo->shouldReceive('getPost')->with(3)->andReturn($post);

        $this->topicRepo->shouldReceive('getTopic')->with(7)->andReturn($topic);
        $this->topicRepo->shouldReceive('getTopicWithUser')->with(7)->andReturn($topicWithUser);
        $this->topicRepo->shouldReceive('updateTopicSubject')->with(7, 'Edited subject')->andReturn(true);

        $repo->shouldReceive('getForumRow')->with(2)->andReturn([
            'minclassread' => 0, 'minclasswrite' => 0, 'minclasscreate' => 0,
        ]);

        $this->postRepo->shouldReceive('updatePostBody')->with(3, 'Edited body', Mockery::type('string'), 1)->andReturn(true);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'edit',
            'id' => 3,
            'subject' => 'Edited subject',
            'body' => 'Edited body',
        ]);

        $response = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('topicid=7', $response->getTargetUrl());
        $this->assertStringContainsString('page=p3#pid3', $response->getTargetUrl());
    }
}
