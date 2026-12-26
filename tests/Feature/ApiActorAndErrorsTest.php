<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TorrentApprovalStatus;
use App\Enums\UserClass;
use App\Exceptions\Handler;
use App\Exceptions\NexusException;
use App\Models\Forum;
use App\Models\Torrent;
use App\Models\User;
use App\Support\Cache\NexusCache;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ApiActorAndErrorsTest extends TestCase
{
    use DatabaseTransactions;

    private function asTokenOwner(User $user): self
    {
        return $this->withToken($user->createToken('test', ['*'])->plainTextToken);
    }

    public function test_attendance_uses_the_token_owner(): void
    {
        $user = $this->makeUser();

        $this->asTokenOwner($user)->postJson('/api/v1/attend')
            ->assertOk()->assertJsonPath('ret', 0)->assertJsonPath('data.uid', $user->id);
    }

    public function test_poll_vote_is_stored_for_the_token_owner(): void
    {
        $user = $this->makeUser();
        $pollId = (int) DB::table('polls')->insertGetId(['added' => now(), 'question' => 'q', 'option0' => 'a', 'option1' => 'b']);

        $this->asTokenOwner($user)->postJson('/api/v1/polls-vote', ['poll_id' => $pollId, 'choice' => 1])
            ->assertOk()->assertJsonPath('ret', 0);

        $this->assertDatabaseHas('pollanswers', ['pollid' => $pollId, 'userid' => $user->id, 'selection' => 1]);
    }

    public function test_parked_user_cannot_comment_through_the_api(): void
    {
        $user = $this->makeUser(['parked' => 1]);
        $torrent = $this->makeTorrent(null, ['approval_status' => TorrentApprovalStatus::ALLOW->value]);

        $this->asTokenOwner($user)->postJson('/api/v1/comments', ['type' => 'torrent', 'torrent_id' => $torrent->id, 'text' => 'x'])
            ->assertForbidden();
        $this->assertDatabaseMissing('comments', ['torrent' => $torrent->id]);
    }

    public function test_api_comment_uses_the_flood_limit_and_keeps_anonymity(): void
    {
        $user = $this->makeUser(['class' => UserClass::USER->value]);
        $torrent = $this->makeTorrent(null, ['approval_status' => TorrentApprovalStatus::ALLOW->value]);
        $body = ['type' => 'torrent', 'torrent_id' => $torrent->id, 'text' => 'x', 'anonymous' => true];

        $this->asTokenOwner($user)->postJson('/api/v1/comments', $body)->assertOk();
        $this->assertDatabaseHas('comments', ['torrent' => $torrent->id, 'user' => $user->id, 'anonymous' => 1]);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/comments', $body)->assertForbidden();
    }

    public function test_malformed_api_parameters_are_not_server_errors(): void
    {
        $user = $this->makeUser(['class' => UserClass::STAFFLEADER->value]);

        $this->asTokenOwner($user)->getJson('/api/v1/comments?type[]=torrent&parent_id=1')->assertUnprocessable();
        $this->getJson('/api/v1/agent-allows/999999999')->assertNotFound();
        $this->deleteJson('/api/v1/agent-allows/1abc')->assertNotFound();
    }

    /** @return array<string, array{\Throwable, int, bool}> */
    public static function errors(): array
    {
        return [
            'sql' => [new QueryException('mysql', 'select secret', [], new \PDOException('SQLSTATE host')), 500, true],
            'type error' => [new \TypeError('secret arg'), 500, true],
            'domain' => [new NexusException('Shown to user'), 200, false],
        ];
    }

    #[DataProvider('errors')]
    public function test_infrastructure_details_do_not_reach_the_client(\Throwable $e, int $status, bool $hidden): void
    {
        $request = Request::create('/api/v1/x', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = (new \ReflectionMethod(Handler::class, 'prepareJsonResponse'))->invoke(app(Handler::class), $request, $e);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(! $hidden, str_contains((string) $response->getContent(), $e->getMessage()));
    }

    /** @param array<string, mixed> $attributes */
    private function makeUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function makeTorrent(?User $owner = null, array $attributes = []): Torrent
    {
        $torrent = Torrent::factory()->owner($owner ?? $this->makeUser())->create($attributes);
        $this->assertInstanceOf(Torrent::class, $torrent);

        return $torrent;
    }

    public function test_api_topic_refreshes_the_cached_forum_counters(): void
    {
        $user = $this->makeUser(['class' => UserClass::STAFFLEADER->value]);
        $forum = Forum::factory()->create(['minclassread' => 0, 'minclasscreate' => 0, 'minclasswrite' => 0]);
        app(NexusCache::class)->put('total_topics_count', 'stale', 600);

        $this->asTokenOwner($user)->postJson('/api/v1/topics', ['forumid' => $forum->getKey(), 'subject' => 's', 'body' => 'b'])->assertOk();

        $this->assertFalse(app(NexusCache::class)->get('total_topics_count'));
    }
}
