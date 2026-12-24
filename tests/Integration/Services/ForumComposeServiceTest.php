<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\Repositories\ForumRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Repositories\PostLookupRepository;
use App\Repositories\TopicRepository;
use App\Services\ForumComposeService;
use App\ViewModels\Forum\ForumComposeViewModel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use Mockery;
use Mockery\MockInterface;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\Concerns\SeedsLegacySettings;
use Tests\TestCase;

/**
 * Unit tests for ForumComposeService.
 *
 * Covers buildComposeFrame (new, reply, quote, edit, unknown),
 * checkWhetherExist (forum/topic/post not found, invalid ID),
 * buildNewTopic, and buildReply.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumComposeServiceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;
    use SeedsLegacySettings;

    private int $initialObLevel;

    /** @var array<string, string> */
    private const LANG_FUNCTIONS = [
        'js_prompt_enter_url' => 'Enter URL',
        'js_prompt_enter_title' => 'Enter title',
        'js_prompt_error' => 'Error',
        'js_prompt_enter_image_url' => 'Enter image URL',
        'js_prompt_enter_item' => 'Enter item',
        'select_color' => 'Color',
        'select_font' => 'Font',
        'select_size' => 'Size',
        'text_more_smilies' => 'More smilies',
        'submit_preview' => 'Preview',
        'submit_edit' => 'Edit',
        'submit_submit' => 'Submit',
        'text_tags' => 'Tags',
        'text_smilies' => 'Smilies',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection()->flushdb();
        $this->initialObLevel = ob_get_level();
        $this->seedTestSettings(['enableattach_attachment' => 'yes']);
    }

    /**
     * Resolve a fresh `ForumComposeService` from the container so that any
     * mocks bound in the test are injected.
     */
    private function service(): ForumComposeService
    {
        return $this->app->make(ForumComposeService::class);
    }

    protected function tearDown(): void
    {
        while (ob_get_level() > $this->initialObLevel) {
            ob_end_clean();
        }
        Mockery::close();
        parent::tearDown();
    }

    /** @return ForumRepositoryInterface&MockInterface */
    private function mockForumRepo(): mixed
    {
        /** @var ForumRepositoryInterface&MockInterface $repo */
        $repo = Mockery::mock(ForumRepositoryInterface::class);
        $repo->shouldIgnoreMissing(false);
        $this->app->instance(ForumRepositoryInterface::class, $repo);

        $topicRepo = Mockery::mock(TopicRepository::class);
        $topicRepo->shouldIgnoreMissing(false);
        $this->app->instance(TopicRepository::class, $topicRepo);

        $postRepo = Mockery::mock(PostLookupRepository::class);
        $postRepo->shouldIgnoreMissing(false);
        $this->app->instance(PostLookupRepository::class, $postRepo);

        return $repo;
    }

    /** @return TopicRepository&MockInterface */
    private function mockTopicRepo(): mixed
    {
        /** @var TopicRepository&MockInterface $repo */
        $repo = $this->app->make(TopicRepository::class);

        return $repo;
    }

    /** @return PostLookupRepository&MockInterface */
    private function mockPostRepo(): mixed
    {
        /** @var PostLookupRepository&MockInterface $repo */
        $repo = $this->app->make(PostLookupRepository::class);

        return $repo;
    }

    /** @param  array<string, mixed>  $data */
    private function setUser(array $data = []): void
    {
        $this->app->instance(ActorContext::class, $this->actor(array_merge(['id' => 1, 'username' => 'testuser', 'class' => 1], $data)));
    }

    /** @param  array<string, mixed>  $query */
    private function setRequest(array $query = []): void
    {
        $request = Request::create('/forums.php', 'GET', $query);
        $this->app->instance('request', $request);
    }

    /**
     * Call a callable while suppressing E_NOTICE/E_WARNING from the
     * legacy rendering system.
     */
    private function assertAbortContains(callable $fn, string ...$needles): void
    {
        try {
            $this->callWithSuppressedErrors($fn);
            $this->fail('Expected abort');
        } catch (HttpResponseException $e) {
            $html = (string) $e->getResponse()->getContent();
            foreach ($needles as $needle) {
                $this->assertStringContainsString(e($needle), $html);
            }
        } catch (\Throwable $e) {
            $this->fail('Expected HttpResponseException, got '.$e::class);
        }
    }

    /** @param  callable(): mixed  $fn */
    private function assertValidationContains(callable $fn, string $field, string $needle): void
    {
        try {
            $fn();
            $this->fail('Expected validation exception');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
            $this->assertStringContainsString($needle, $e->errors()[$field][0]);
        }
    }

    private function callWithSuppressedErrors(callable $fn): mixed
    {
        set_error_handler(function (int $severity): bool {
            return true;
        }, E_NOTICE | E_WARNING | E_USER_NOTICE | E_USER_WARNING);

        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    // --- buildComposeFrame: unknown type ---

    public function test_build_compose_frame_unknown_type_returns_empty(): void
    {
        $this->mockForumRepo();
        $this->setUser();

        $result = $this->service()->buildComposeFrame(1, 'invalid_type');

        $this->assertNull($result);
    }

    // --- buildComposeFrame: quote with post not found ---

    public function test_build_compose_frame_quote_nonexistent_post_aborts(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $this->mockPostRepo()->shouldReceive('getPostForQuote')->with(999)->andReturn(null);

        $this->assertValidationContains(
            fn () => $this->service()->buildComposeFrame(999, 'quote'),
            'postid',
            (string) __('forums.std_no_post_id'),
        );
    }

    // --- buildComposeFrame: edit with post not found ---

    public function test_build_compose_frame_edit_nonexistent_post_returns_empty(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $this->mockPostRepo()->shouldReceive('getPostForEdit')->with(999)->andReturn(null);

        $result = $this->service()->buildComposeFrame(999, 'edit');

        $this->assertNull($result);
    }

    // --- buildComposeFrame: new topic (golden path) ---

    public function test_build_compose_frame_new_topic_returns_title_and_body(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $repo->shouldReceive('getForumName')->with(1)->andReturn('Test Forum');

        $result = $this->callWithSuppressedErrors(fn () => $this->service()->buildComposeFrame(1, 'new'));

        $this->assertInstanceOf(ForumComposeViewModel::class, $result);
        $this->assertSame(
            __('forums.text_new_topic_in').' <a href="/forums?action=viewforum&amp;forumid=1">Test Forum</a> '.__('forums.text_forum'),
            rtrim((string) $result->titleHtml, "\n"),
        );
        $this->assertTrue($result->hasSubject);
        $this->assertSame('new', $result->hiddenType);
        $this->assertSame(1, $result->hiddenId);
        $this->assertNull($result->postid);
    }

    // --- buildComposeFrame: reply (golden path) ---

    public function test_build_compose_frame_reply_returns_title_and_body(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $this->mockTopicRepo()->shouldReceive('getTopicSubject')->with(1)->andReturn('Test Topic');

        $result = $this->callWithSuppressedErrors(fn () => $this->service()->buildComposeFrame(1, 'reply'));

        $this->assertInstanceOf(ForumComposeViewModel::class, $result);
        $this->assertSame(
            __('forums.text_reply_to_topic').' <a href="/forums?action=viewtopic&amp;topicid=1">Test Topic</a> ',
            rtrim((string) $result->titleHtml, "\n"),
        );
        $this->assertFalse($result->hasSubject);
        $this->assertSame('reply', $result->hiddenType);
    }

    // --- buildComposeFrame: quote (golden path) ---

    public function test_build_compose_frame_quote_with_post_returns_title_and_body(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $this->mockPostRepo()->shouldReceive('getPostForQuote')->with(1)->andReturn([
            'topicid' => 5,
            'topic_subject' => 'Quoted Topic',
            'username' => 'poster',
            'body' => 'Quoted text',
        ]);

        $result = $this->callWithSuppressedErrors(fn () => $this->service()->buildComposeFrame(1, 'quote'));

        $this->assertInstanceOf(ForumComposeViewModel::class, $result);
        $this->assertSame(
            __('forums.text_reply_to_topic').' <a href="/forums?action=viewtopic&amp;topicid=5">Quoted Topic</a> ',
            rtrim((string) $result->titleHtml, "\n"),
        );
        $this->assertStringContainsString('[quote=poster]', $result->body);
        $this->assertStringContainsString('Quoted text', $result->body);
        $this->assertSame(1, $result->postid);
        $this->assertSame(5, $result->hiddenId);
        $this->assertSame('reply', $result->hiddenType);
    }

    // --- buildComposeFrame: edit (golden path) ---

    public function test_build_compose_frame_edit_with_post_returns_title_and_body(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $this->mockPostRepo()->shouldReceive('getPostForEdit')->with(1)->andReturn([
            'topicid' => 5,
            'topic_subject' => 'Edit Topic',
            'body' => 'Edit text',
            'is_first_post' => true,
        ]);

        $result = $this->callWithSuppressedErrors(fn () => $this->service()->buildComposeFrame(1, 'edit'));

        $this->assertInstanceOf(ForumComposeViewModel::class, $result);
        $this->assertSame(__('forums.text_edit_post'), rtrim((string) $result->titleHtml, "\n"));
        $this->assertSame('Edit text', $result->body);
        $this->assertTrue($result->hasSubject);
        $this->assertSame('Edit Topic', $result->subject);
    }

    // --- checkWhetherExist ---

    public function test_check_whether_exist_forum_not_found_aborts(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $repo->shouldReceive('getForumRow')->with(999)->andReturn(null);

        $this->assertValidationContains(
            fn () => $this->service()->checkWhetherExist(999, 'forum'),
            'id',
            (string) __('forums.std_no_forum_id'),
        );
    }

    public function test_check_whether_exist_topic_not_found_aborts(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $this->mockTopicRepo()->shouldReceive('topicExists')->with(999)->andReturn(null);

        $this->assertValidationContains(
            fn () => $this->service()->checkWhetherExist(999, 'topic'),
            'topicid',
            (string) __('forums.std_bad_topic_id'),
        );
    }

    public function test_check_whether_exist_post_not_found_aborts(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $this->mockPostRepo()->shouldReceive('postExists')->with(999)->andReturn(null);

        $this->assertValidationContains(
            fn () => $this->service()->checkWhetherExist(999, 'post'),
            'topicid',
            (string) __('forums.std_no_post_id'),
        );
    }

    public function test_check_whether_exist_invalid_id_aborts(): void
    {
        $this->mockForumRepo();
        $this->setUser();

        // 'Invalid ID' + the std-message frame pin assertId(id, stdhead:
        // true): removing it falls through to forumExists() → std_no_forum_id,
        // flipping stdhead renders the int-error partial instead.
        $this->assertAbortContains(
            fn () => $this->service()->checkWhetherExist(0, 'forum'),
            'Invalid ID',
            'nx-box--500',
        );
    }

    public function test_check_whether_exist_forum_found_does_not_abort(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();

        $repo->shouldReceive('getForumRow')->with(1)->andReturn(['id' => 1, 'name' => 'Test Forum', 'minclassread' => 0, 'minclasscreate' => 0]);

        $this->callWithSuppressedErrors(fn () => $this->service()->checkWhetherExist(1, 'forum'));

        $this->expectNotToPerformAssertions();
    }

    public function test_check_whether_exist_hidden_forum_aborts(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser(['class' => 1]);

        $repo->shouldReceive('getForumRow')->with(1)->andReturn(['id' => 1, 'name' => 'Hidden Forum', 'minclassread' => 10, 'minclasscreate' => 10]);

        $this->assertAbortContains(
            fn () => $this->service()->checkWhetherExist(1, 'forum'),
            (string) __('forums.std_unpermitted_viewing_topic'),
        );
    }

    // --- buildNewTopic ---

    public function test_build_new_topic_with_valid_forumid_returns_compose_frame(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();
        $this->setRequest(['forumid' => 1]);

        $repo->shouldReceive('getForumRow')->with(1)->andReturn(['id' => 1, 'name' => 'Test Forum', 'minclassread' => 0, 'minclasscreate' => 0]);
        $repo->shouldReceive('getForumName')->with(1)->andReturn('Test Forum');

        $result = $this->callWithSuppressedErrors(fn () => $this->service()->buildNewTopic(Request::create('/forums.php', 'GET', ['forumid' => 1])));

        $this->assertInstanceOf(ForumComposeViewModel::class, $result);
        $this->assertStringContainsString('Test Forum', (string) $result->titleHtml);
    }

    // --- buildReply ---

    public function test_build_reply_with_valid_topicid_returns_compose_frame(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();
        $this->setRequest(['topicid' => 1]);

        $this->mockTopicRepo()->shouldReceive('topicExists')->with(1)->andReturn(1);
        $repo->shouldReceive('getForumRow')->with(1)->andReturn(['id' => 1, 'name' => 'Test Forum', 'minclassread' => 0, 'minclasscreate' => 0]);
        $this->mockTopicRepo()->shouldReceive('getTopicSubject')->with(1)->andReturn('Test Topic');

        $result = $this->callWithSuppressedErrors(fn () => $this->service()->buildReply(Request::create('/forums.php', 'GET', ['topicid' => 1])));

        $this->assertInstanceOf(ForumComposeViewModel::class, $result);
        $this->assertStringContainsString('Test Topic', (string) $result->titleHtml);
    }

    // --- component render ---

    public function test_compose_component_renders_form_and_editor(): void
    {
        $repo = $this->mockForumRepo();
        $this->setUser();
        $repo->shouldReceive('getForumName')->with(1)->andReturn('Test Forum');

        $vm = $this->callWithSuppressedErrors(fn () => $this->service()->buildComposeFrame(1, 'new'));
        $this->assertInstanceOf(ForumComposeViewModel::class, $vm);

        $html = $this->callWithSuppressedErrors(
            fn () => Blade::render(
                '<x-forum.compose :vm="$vm" />',
                ['vm' => $vm],
            )
        );

        $this->assertStringContainsString('id="compose"', $html);
        $this->assertStringContainsString('name="type" value="new"', $html);
        $this->assertStringContainsString('name="subject"', $html);
        $this->assertStringContainsString('bbcode-editor', $html);
        $this->assertStringContainsString('wire:name="bbcode-editor"', $html);
        $this->assertStringContainsString('Test Forum', $html);
    }
}
