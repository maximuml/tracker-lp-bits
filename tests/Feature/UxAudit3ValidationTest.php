<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Forum;
use App\Models\User;
use App\Support\Cache\NexusCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * UX-audit-3 №2: input-validation failures on legacy write endpoints
 * redirect back with field errors and flashed input instead of destroying
 * the page with a full-page abort.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class UxAudit3ValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_message_with_empty_body_redirects_back_with_errors(): void
    {
        /** @var User $sender */
        $sender = User::factory()->create();
        /** @var User $receiver */
        $receiver = User::factory()->create();

        $response = $this->withNexusCookie($sender)
            ->from('/web/messages?action=send')
            ->post('/web/messages/send', [
                'receiver' => $receiver->id,
                'subject' => 'hi',
                'body' => '',
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('body');
        $this->assertNotSame(403, $response->getStatusCode());
    }

    public function test_forum_post_with_empty_body_redirects_back_with_errors(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Forum $forum */
        $forum = Forum::factory()->create();
        app(NexusCache::class)->redis?->flushDB();

        $response = $this->withNexusCookie($user)
            ->from('/web/forums?action=post&type=new&id='.$forum->id)
            ->post('/web/forums/post', [
                'action' => 'post',
                'type' => 'new',
                'id' => $forum->id,
                'subject' => 'topic subject',
                'body' => '',
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('body');
    }

    public function test_offer_vote_with_invalid_value_redirects_back(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withNexusCookie($user)
            ->from('/web/offers?id=1&off_details=1')
            ->post('/web/offers/vote', [
                'id' => 1,
                'vote' => 'evil',
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('vote');
    }
}
