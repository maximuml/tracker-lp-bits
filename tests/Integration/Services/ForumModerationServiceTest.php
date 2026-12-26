<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\BonusLedgerServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\UserClass;
use App\Models\Topic;
use App\Models\User;
use App\Services\ForumModerationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\TestCase;

/**
 * Pins ForumModerationService authorization gates — the moderation paths
 * must abort for guests/missing topics instead of acting.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumModerationServiceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;

    private ForumModerationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ForumModerationService::class);
    }

    public function test_set_locked_aborts_for_guest(): void
    {
        /** @var Topic $topic */
        $topic = Topic::factory()->create();
        $this->app->instance(ActorContext::class, $this->actor([]));

        $request = Request::create('/forums/moderation', 'POST', [
            'topicid' => $topic->id,
            'locked' => 1,
        ]);

        $this->expectException(HttpResponseException::class);
        $this->service->setLocked($request);
    }

    public function test_set_locked_aborts_for_missing_topic(): void
    {
        $this->app->instance(ActorContext::class, $this->actor(['id' => 1]));

        $request = Request::create('/forums/moderation', 'POST', [
            'topicid' => 99999999,
            'locked' => 1,
        ]);

        $this->expectException(HttpResponseException::class);
        $this->service->setLocked($request);
    }

    public function test_set_sticky_aborts_for_guest(): void
    {
        /** @var Topic $topic */
        $topic = Topic::factory()->create();
        $this->app->instance(ActorContext::class, $this->actor([]));

        $request = Request::create('/forums/moderation', 'POST', [
            'topicid' => $topic->id,
            'sticky' => 'yes',
        ]);

        $this->expectException(HttpResponseException::class);
        $this->service->setSticky($request);
    }

    public function test_delete_topic_aborts_for_guest(): void
    {
        /** @var Topic $topic */
        $topic = Topic::factory()->create();
        $this->app->instance(ActorContext::class, $this->actor([]));

        $request = Request::create('/forums/moderation', 'POST', [
            'topicid' => $topic->id,
        ]);

        $this->expectException(HttpResponseException::class);
        $this->service->deleteTopic($request);
    }

    public function test_set_locked_denied_for_regular_member(): void
    {
        // A member without POST_MANAGE and not a forum moderator must be
        // refused — the LogicalNot mutant on the policy check inverts
        // exactly this gate.
        /** @var Topic $topic */
        $topic = Topic::factory()->create();
        /** @var User $member */
        $member = User::factory()->create(['class' => UserClass::USER->value]);
        $this->app->instance(ActorContext::class, $this->actor($member->getAttributes()));

        $request = Request::create('/forums/moderation', 'POST', [
            'topicid' => $topic->id,
            'locked' => 1,
        ]);

        try {
            $this->service->setLocked($request);
            $this->fail('Expected permission denied for regular member');
        } catch (HttpResponseException) {
            $this->assertSame(0, (int) DB::table('topics')->where('id', $topic->id)->value('locked'));
        }
    }

    public function test_set_locked_allowed_for_staff_and_actually_locks(): void
    {
        /** @var Topic $topic */
        $topic = Topic::factory()->create();
        /** @var User $staff */
        $staff = User::factory()->create(['class' => UserClass::ADMINISTRATOR->value]);
        $this->app->instance(ActorContext::class, $this->actor($staff->getAttributes()));

        $request = Request::create('/forums/moderation', 'POST', [
            'topicid' => $topic->id,
            'locked' => 1,
        ]);

        $this->service->setLocked($request);

        $this->assertSame(1, (int) DB::table('topics')->where('id', $topic->id)->value('locked'));
    }

    public function test_topic_stays_when_the_bonus_reversal_fails(): void
    {
        /** @var Topic $topic */
        $topic = Topic::factory()->create();
        $ledger = Mockery::mock(BonusLedgerServiceInterface::class);
        $ledger->shouldReceive('revoke')->andThrow(new \RuntimeException('ledger down'));
        $this->app->instance(BonusLedgerServiceInterface::class, $ledger);

        try {
            app(ForumModerationService::class)->deleteTopicById((int) $topic->id);
            $this->fail('Expected the ledger failure to surface');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('topics', ['id' => $topic->id]);
        }
    }
}
