<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Poll;
use App\Models\PollAnswer;
use App\Models\User;
use App\Repositories\IndexRepository;
use App\Repositories\PollRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit wave 5 API/data regressions (N19/N20).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class Audit5ApiDataTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null', 'app.debug' => false]);
    }

    public function test_poll_results_include_zero_string_option(): void
    {
        /** @var Poll $poll */
        $poll = Poll::factory()->create(['option0' => '0', 'option1' => 'yes']);
        /** @var User $user */
        $user = User::factory()->create();
        PollAnswer::create(['pollid' => $poll->id, 'userid' => $user->id, 'selection' => 0]);

        Cache::flush();
        $results = app(IndexRepository::class)->getPollResults((int) $poll->id);

        $zeroOption = collect($results)->firstWhere('option', '0');
        $this->assertNotNull($zeroOption, 'Audit5 N19: option "0" must not disappear from results');
        $this->assertSame(1, $zeroOption['count']);
    }

    public function test_poll_update_through_repository_clears_result_cache(): void
    {
        /** @var Poll $poll */
        $poll = Poll::factory()->create(['option0' => 'OLDQ']);

        Cache::flush();
        $repo = app(PollRepository::class);
        $before = app(IndexRepository::class)->getPollResults((int) $poll->id);
        $this->assertSame('OLDQ', collect($before)->firstWhere('index', 0)['option'] ?? null);

        // Audit5 N20: createOrUpdate must invalidate the cached results.
        $repo->createOrUpdate(['option0' => 'NEWQ'], (int) $poll->id);

        $after = app(IndexRepository::class)->getPollResults((int) $poll->id);
        $this->assertSame('NEWQ', collect($after)->firstWhere('index', 0)['option'] ?? null);
    }
}
