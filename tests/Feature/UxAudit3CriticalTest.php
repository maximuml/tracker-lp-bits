<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * UX-audit-3 criticals: validation failures must redirect back with the
 * error flashed and the input preserved, and the shared chrome must render
 * flashed errors — instead of a full-page abort that destroyed typed input.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class UxAudit3CriticalTest extends TestCase
{
    use DatabaseTransactions;

    public function test_news_add_with_empty_body_redirects_back_with_errors_and_input(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();

        $response = $this->withNexusCookie($user)
            ->from('/web/news')
            ->post('/web/news/add', [
                'subject' => 'Typed title',
                'body' => '',
            ]);

        $response->assertRedirect('/web/news');
        $response->assertSessionHasErrors('body');
        $response->assertSessionHasInput(['subject' => 'Typed title']);
    }

    public function test_news_add_with_empty_subject_preserves_typed_body(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();

        $response = $this->withNexusCookie($user)
            ->from('/web/news')
            ->post('/web/news/add', [
                'subject' => '',
                'body' => 'The whole typed article',
            ]);

        $response->assertRedirect('/web/news');
        $response->assertSessionHasErrors('subject');
        $response->assertSessionHasInput(['body' => 'The whole typed article']);
    }

    public function test_shared_chrome_renders_flashed_errors_on_legacy_pages(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();

        $this->withNexusCookie($user)
            ->from('/web/news')
            ->post('/web/news/add', ['subject' => '', 'body' => 'x']);

        $page = $this->withNexusCookie($user)->get('/web/news');

        $page->assertOk();
        $html = (string) $page->getContent();
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString((string) __('news.std_news_title_empty'), $html);
    }

    public function test_news_notify_checkbox_keeps_submitted_state_after_validation_failure(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();

        // Submitted checked: the re-rendered form keeps it checked.
        $this->withNexusCookie($user)
            ->from('/web/news')
            ->post('/web/news/add', ['subject' => '', 'body' => 'x', 'notify' => 'yes']);
        $page = $this->withNexusCookie($user)->get('/web/news');
        $this->assertMatchesRegularExpression(
            '/<input type="checkbox" name="notify" value="yes" checked/',
            (string) $page->getContent(),
        );

        // Submitted unchecked: a saved/default checked state must not resurrect.
        $this->withNexusCookie($user)
            ->from('/web/news')
            ->post('/web/news/add', ['subject' => '', 'body' => 'x']);
        $page = $this->withNexusCookie($user)->get('/web/news');
        $this->assertDoesNotMatchRegularExpression(
            '/<input type="checkbox" name="notify" value="yes" checked/',
            (string) $page->getContent(),
        );
    }

    public function test_offer_create_with_empty_name_preserves_typed_input(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();
        $category = (int) Category::query()->value('id');

        $response = $this->withNexusCookie($user)
            ->from('/web/offers?add_offer=1')
            ->post('/web/offers/create', [
                'name' => '',
                'type' => $category,
                'body' => 'Typed offer description',
                'picture' => 'https://example.com/pic.png',
            ]);

        $response->assertSessionHasErrors('name');
        $response->assertSessionHasInput(['body' => 'Typed offer description']);
    }

    public function test_offer_create_with_empty_category_flashes_error(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();

        $response = $this->withNexusCookie($user)
            ->from('/web/offers?add_offer=1')
            ->post('/web/offers/create', [
                'name' => 'Valid name',
                'type' => 0,
                'body' => 'Valid description',
            ]);

        $response->assertSessionHasErrors('type');
        $response->assertSessionHasInput(['name' => 'Valid name']);
    }

    public function test_offer_form_renders_old_input_after_validation_failure(): void
    {
        /** @var User $user */
        $user = User::factory()->admin()->create();

        $this->withNexusCookie($user)
            ->from('/web/offers?add_offer=1')
            ->post('/web/offers/create', [
                'name' => '',
                'type' => 0,
                'body' => 'Restored description text',
            ]);

        $page = $this->withNexusCookie($user)->get('/web/offers?add_offer=1');

        $page->assertOk();
        $html = (string) $page->getContent();
        $this->assertStringContainsString('Restored description text', $html);
    }
}
