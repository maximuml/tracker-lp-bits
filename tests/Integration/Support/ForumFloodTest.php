<?php

declare(strict_types=1);

namespace Tests\Integration\Support;

use App\Models\User;
use App\Support\ForumFlood;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ForumFloodTest extends TestCase
{
    use DatabaseTransactions;

    public function test_wait_is_read_from_the_database(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['last_post' => null]);
        $this->assertSame(0, ForumFlood::secondsLeft($user->id));

        DB::table('users')->where('id', $user->id)->update(['last_post' => date('Y-m-d H:i:s', time() - 3)]);
        $this->assertEqualsWithDelta(7, ForumFlood::secondsLeft($user->id), 1);

        DB::table('users')->where('id', $user->id)->update(['last_post' => date('Y-m-d H:i:s', time() - 11)]);
        $this->assertSame(0, ForumFlood::secondsLeft($user->id));
    }
}
