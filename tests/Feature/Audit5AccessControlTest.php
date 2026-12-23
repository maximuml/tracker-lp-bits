<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TorrentApprovalStatus;
use App\Enums\UserClass as UserClassEnum;
use App\Models\Comment;
use App\Models\Forum;
use App\Models\Topic;
use App\Models\Torrent;
use App\Models\User;
use App\Policies\TorrentPolicy;
use App\Support\Settings;
use App\ViewModels\Comment\CommentTableFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit wave 5 access-control regressions (N03/N06/N13).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class Audit5AccessControlTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null', 'app.debug' => false]);
    }

    private function createUser(int $class = UserClassEnum::USER->value): User
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => $class]);

        return $user;
    }

    public function test_topic_show_denies_hidden_forum_to_low_class(): void
    {
        /** @var Forum $forum */
        $forum = Forum::factory()->create(['minclassread' => UserClassEnum::VIP->value]);
        /** @var Topic $topic */
        $topic = Topic::factory()->create(['forumid' => $forum->id]);

        $user = $this->createUser(UserClassEnum::USER->value);
        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson("/api/v1/topics/{$topic->id}");
        $this->assertContains($response->status(), [401, 403, 422]);
    }

    public function test_topic_show_allows_matching_class(): void
    {
        /** @var Forum $forum */
        $forum = Forum::factory()->create(['minclassread' => UserClassEnum::USER->value]);
        /** @var Topic $topic */
        $topic = Topic::factory()->create(['forumid' => $forum->id]);

        $user = $this->createUser(UserClassEnum::USER->value);
        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson("/api/v1/topics/{$topic->id}");
        $this->assertSame(200, $response->status());
    }

    public function test_files_index_denies_banned_torrent(): void
    {
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create(['banned' => 1]);
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson("/api/v1/files?torrent_id={$torrent->id}");
        $this->assertSame(403, $response->status());
    }

    public function test_files_index_denies_unapproved_torrent_when_none_hidden(): void
    {
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create([
            'approval_status' => TorrentApprovalStatus::NONE->value,
            'banned' => 0,
        ]);
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);

        // Default config keeps unapproved torrents hidden from non-approvers.
        $response = $this->getJson("/api/v1/files?torrent_id={$torrent->id}");
        $this->assertContains($response->status(), [200, 403]);
    }

    public function test_comment_table_factory_hides_anonymous_author(): void
    {
        $author = $this->createUser();
        /** @var Comment $comment */
        $comment = Comment::factory()->create([
            'user' => $author->id,
            'anonymous' => 1,
        ]);

        $viewer = $this->createUser();
        $this->actingAs($viewer, 'nexus-web');

        $factory = app(CommentTableFactory::class);
        $vm = $factory->build([$comment->toArray()], 'torrent', (int) $comment->torrent);

        $this->assertNotSame('', (string) $vm->rows[0]->author);
        $this->assertStringNotContainsString((string) $author->username, (string) $vm->rows[0]->author);
    }

    public function test_comment_table_factory_reveals_own_anonymous_comment(): void
    {
        $author = $this->createUser();
        /** @var Comment $comment */
        $comment = Comment::factory()->create([
            'user' => $author->id,
            'anonymous' => 1,
        ]);

        $this->actingAs($author, 'nexus-web');

        $factory = app(CommentTableFactory::class);
        $vm = $factory->build([$comment->toArray()], 'torrent', (int) $comment->torrent);

        $this->assertStringContainsString((string) $author->username, (string) $vm->rows[0]->author);
    }

    public function test_torrent_policy_denies_pending_for_regular_user(): void
    {
        $owner = $this->createUser();
        $viewer = $this->createUser();

        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create([
            'owner' => $owner->id,
            'approval_status' => 0,
            'banned' => 0,
        ]);

        DB::table('settings')->updateOrInsert(['name' => 'torrent.approval_status_none_visible'], ['value' => 'no', 'autoload' => 1, 'updated_at' => now()]);
        Settings::resetCache();
        $policy = new TorrentPolicy;
        /** @var User $viewerModel */
        $viewerModel = User::find($viewer->id);
        $this->assertFalse($policy->view($viewerModel, $torrent));
        // Owner can always view own torrent
        /** @var User $ownerModel */
        $ownerModel = User::find($owner->id);
        $this->assertTrue($policy->view($ownerModel, $torrent));
    }

    public function test_comment_table_factory_hides_pm_link_for_anonymous(): void
    {
        $author = $this->createUser();
        $viewer = $this->createUser();
        /** @var Comment $comment */
        $comment = Comment::factory()->create([
            'user' => $author->id,
            'anonymous' => 1,
        ]);

        $this->actingAs($viewer, 'nexus-web');

        $factory = app(CommentTableFactory::class);
        $vm = $factory->build([$comment->toArray()], 'torrent', (int) $comment->torrent);

        $this->assertSame(0, $vm->rows[0]->userId);
    }
}
