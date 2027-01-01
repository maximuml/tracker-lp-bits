<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumPostingServiceTest extends ForumServiceTestCase
{
    public function test_handle_post_aborts_when_subject_empty_for_new_topic(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => '',
            'body' => 'Test body',
        ]);

        $this->assertValidationError($request, 'subject', (string) __('forums.std_must_enter_subject'));
    }

    public function test_handle_post_aborts_when_subject_too_long(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings();
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => str_repeat('x', 120),
            'body' => 'Test body',
        ]);

        $this->assertValidationError($request, 'subject', (string) __('forums.std_subject_limited'));
    }

    public function test_handle_post_aborts_when_body_empty(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'Valid subject',
            'body' => '',
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_handle_post_trims_subject_before_length_validation(): void
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);

        // raw length 101 exceeds the limit, trimmed length 99 passes —
        // the body validation error proves the subject length check passed
        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => ' '.str_repeat('x', 99).' ',
            'body' => '',
        ]);

        $this->assertValidationError($request, 'body', (string) __('forums.std_no_body_text'));
    }

    public function test_handle_post_treats_whitespace_only_body_as_empty(): void
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ]);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'Valid subject',
            'body' => "   \n  ",
        ]);

        $this->assertValidationError($request, 'body', (string) __('forums.std_no_body_text'));
    }

    public function test_handle_post_aborts_when_forumpost_disabled(): void
    {
        $this->mockForumRepo();
        $this->authenticatedUser(['forumpost' => false]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'Valid subject',
            'body' => 'Test body',
        ]);

        $this->assertAbortContent($request, (string) __('forums.std_sorry'));
    }

    public function test_handle_post_proceeds_when_forumpost_flag_absent(): void
    {
        $this->mockForumRepo();
        // null coalesces through `?? true` — the flag defaults to allowed
        $this->authenticatedUser(['forumpost' => null]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'unknown-kind',
            'id' => 1,
            'body' => 'Test body',
        ]);

        $this->assertInstanceOf(RedirectResponse::class, $this->callService($request));
    }

    public function test_handle_post_unknown_type_redirects_to_forums(): void
    {
        $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'invalid_type',
            'id' => 1,
            'subject' => 'Test',
            'body' => 'Test body',
        ]);

        $result = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/forums', $result->getTargetUrl());
    }

    public function test_handle_post_redirects_when_forum_row_not_found(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser();
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn(null);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'Test subject',
            'body' => 'Test body',
        ]);

        $result = $this->callService($request);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/forums', $result->getTargetUrl());
    }

    public function test_handle_post_permission_denied_when_class_too_low(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser(['class' => 'user']);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn([
            'minclassread' => 50,
            'minclasswrite' => 50,
            'minclasscreate' => 50,
        ]);

        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 1,
            'subject' => 'Test subject',
            'body' => 'Test body',
        ]);

        $this->assertServiceThrows($request);
    }

    public function test_handle_post_outputs_error_when_user_cannot_post(): void
    {
        $repo = $this->mockForumRepo();
        $this->authenticatedUser(['forumpost' => false]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        // abort() renders the error page (header + message + footer) and
        // throws HttpResponseException with the rendered HTML.
        $request = Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => 'new',
            'id' => 0,
            'subject' => 'Test',
            'body' => 'Test body',
        ]);

        $output = '';
        ob_start();
        try {
            $this->callService($request);
        } catch (HttpResponseException $e) {
            $output = (string) $e->getResponse()->getContent();
        } catch (\Throwable) {
            // Other exceptions may occur in the test environment
        } finally {
            ob_end_clean();
        }

        // htmlstrip=false keeps the '(<a ...' inbox link raw — flipping it
        // escapes the tag to &lt;a entities. The bare href alone appears in
        // the page chrome, so the paren makes the needle body-specific.
        $this->assertStringContainsString('(<a href="/web/messages">', $output);
    }

    /**
     * Permission denial must NOT surface as a ValidationException — the
     * inverse of assertServiceThrows, which cannot tell a guard abort from
     * a downstream validation failure.
     */
    private function assertPermissionDenied(Request $request): void
    {
        try {
            $this->callService($request);
            $this->fail('Expected permission denial, service returned');
        } catch (ValidationException $e) {
            $this->fail('Permission check passed — expected denial, got validation error: '.json_encode($e->errors()));
        } catch (\Throwable) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param array<string, mixed> $forumRow */
    private function postRequest(array $forumRow, string $type, int $class, ?int $topicForumId = null): Request
    {
        $repo = $this->mockForumRepo();
        $this->actingAsUser(['class' => $class]);
        $this->seedSettings(['maxsubjectlength' => 100]);
        $this->mockCache();

        $repo->shouldReceive('forumExists')->with(1)->andReturn(true);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn($forumRow);
        if ($topicForumId !== null) {
            $this->topicRepo->shouldReceive('topicExists')->with(1)->andReturn($topicForumId);
        }

        return Request::create('/forums.php', 'POST', [
            'action' => 'post',
            'type' => $type,
            'id' => 1,
            'subject' => 'Valid subject',
            'body' => '',
        ]);
    }

    public function test_handle_post_class_equal_to_minclass_passes_permission(): void
    {
        // boundary: 1 < 1 is false on every operand — flipping any of the
        // three strict comparisons to <= denies and the body validation
        // error never surfaces
        $request = $this->postRequest([
            'minclassread' => 1,
            'minclasswrite' => 1,
            'minclasscreate' => 1,
        ], 'new', 1);

        $this->assertValidationError($request, 'body', (string) __('forums.std_no_body_text'));
    }

    public function test_handle_post_denied_when_class_below_minclasswrite_only(): void
    {
        $request = $this->postRequest([
            'minclassread' => 0,
            'minclasswrite' => 5,
            'minclasscreate' => 0,
        ], 'new', 1);

        $this->assertPermissionDenied($request);
    }

    public function test_handle_post_denied_when_class_below_minclassread_only(): void
    {
        $request = $this->postRequest([
            'minclassread' => 5,
            'minclasswrite' => 0,
            'minclasscreate' => 0,
        ], 'new', 1);

        $this->assertPermissionDenied($request);
    }

    public function test_handle_post_reply_type_ignores_minclasscreate(): void
    {
        // reply never evaluates minclasscreate: 1 < 15 would deny if the
        // type === 'new' guard mutated — the body validation error proves
        // the permission check passed
        $request = $this->postRequest([
            'minclassread' => 0,
            'minclasswrite' => 0,
            'minclasscreate' => 15,
        ], 'reply', 1, 1);

        $this->assertValidationError($request, 'body', (string) __('forums.std_no_body_text'));
    }
}
