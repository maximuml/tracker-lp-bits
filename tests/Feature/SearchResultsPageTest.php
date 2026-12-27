<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Repositories\MeiliSearchRepositoryInterface;
use App\Models\Category;
use App\Models\SearchBox;
use App\Models\Torrent;
use App\Models\User;
use App\Support\Cache\NexusCache;
use App\Support\State\SettingsState;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::HTTP_FEATURE)]
final class SearchResultsPageTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        $mode = (int) SearchBox::factory()->create()->getKey();
        $this->categoryId = (int) Category::factory()->create(['mode' => $mode])->getKey();
        SettingsState::instance()->settings = [
            'meilisearch' => ['enabled' => 'no'],
            'main' => ['browsecat' => (string) $mode],
            'torrent' => ['approval_status_none_visible' => 'yes'],
        ];
        app(NexusCache::class)->forget('category_list_mode_'.$mode);
        /** @var User $user */
        $user = User::factory()->create(['torrentsperpage' => 2]);
        $this->user = $user;
    }

    protected function tearDown(): void
    {
        SettingsState::instance()->settings = null;

        parent::tearDown();
    }

    public function test_results_show_heading_count_sorting_and_the_shared_filter_panel(): void
    {
        $this->torrent('Zebra Alpha');
        $this->torrent('Zebra Beta');
        $this->torrent('Unrelated');

        $html = $this->search(['search' => 'zebra']);

        $this->assertStringContainsString('<h1 class="nxm-pagehead">Search results for “zebra”</h1>', $html);
        $this->assertStringContainsString('2 torrents found', $html);
        $this->assertStringContainsString('id="ksearchboxmain"', $html);
        $this->assertStringContainsString('action="/web/search" class="nxm-searchpanel"', $html);
        $this->assertStringContainsString('href="/web/search?search=zebra&amp;sort=5&amp;type=desc"', $html);
        $this->assertStringContainsString('Zebra Alpha', $html);
        $this->assertStringNotContainsString('Unrelated', $html);
        $this->assertStringNotContainsString('class="nxm-applied"', $html);
    }

    public function test_filters_narrow_results_and_survive_paging_and_removal(): void
    {
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->torrent('Zebra '.$name, ['size' => 5 * 1024 ** 3]);
        }
        $this->torrent('Zebra Small', ['size' => 1024]);

        $html = $this->search(['search' => 'zebra', 'search_area' => '0', 'size_begin' => '2', 'cat'.$this->categoryId => '1']);

        $this->assertStringContainsString('3 torrents found', $html);
        $this->assertStringNotContainsString('Zebra Small', $html);
        $this->assertStringContainsString('href="/web/search?search=zebra&amp;search_area=0&amp;cat'.$this->categoryId.'=1"', $html);
        $this->assertStringContainsString('href="/web/search?search=zebra&amp;search_area=0">Reset all</a>', $html);
        $this->assertSame(1, preg_match('/href="(\/web\/search\?[^"]*page=1)"/', $html, $next));
        $nextUrl = html_entity_decode($next[1] ?? '');
        $this->assertStringContainsString('size_begin=2', $nextUrl);
        $this->assertStringContainsString('cat'.$this->categoryId.'=1', $nextUrl);

        $second = $this->withNexusCookie($this->user)->get($nextUrl);
        $second->assertOk();
        $this->assertStringContainsString('3 torrents found', (string) $second->getContent());
        $this->assertStringNotContainsString('Zebra Small', (string) $second->getContent());
    }

    public function test_dead_torrents_are_included_unless_filtered_out(): void
    {
        $this->torrent('Zebra Active');
        $this->torrent('Zebra Dead', ['visible' => 0]);

        $this->assertStringContainsString('2 torrents found', $this->search(['search' => 'zebra']));

        $active = $this->search(['search' => 'zebra', 'incldead' => '1']);
        $this->assertStringContainsString('1 torrent found', $active);
        $this->assertStringContainsString('class="nxm-applied"', $active);
    }

    public function test_uploader_search_hides_anonymous_uploads_of_other_users(): void
    {
        /** @var User $uploader */
        $uploader = User::factory()->create(['username' => 'zebrauploader']);
        $this->torrent('Signed Upload', ['owner' => $uploader->id]);
        $this->torrent('Secret Upload', ['owner' => $uploader->id, 'anonymous' => 1]);

        $html = $this->search(['search' => 'zebrauploader', 'search_area' => '3']);

        $this->assertStringContainsString('Signed Upload', $html);
        $this->assertStringNotContainsString('Secret Upload', $html);
    }

    public function test_description_search_reads_the_description(): void
    {
        $torrent = $this->torrent('Plain Name');
        DB::table('torrent_extras')->updateOrInsert(['torrent_id' => $torrent->id], ['descr' => 'zebra in the text']);

        $this->assertStringContainsString('Plain Name', $this->search(['search' => 'zebra', 'search_area' => '1']));
    }

    public function test_every_word_counts_and_wildcards_are_literal(): void
    {
        $this->torrent('Zebra one two three four');
        $this->torrent('Zebra one two three');
        $this->torrent('Zebra 100% live');

        $this->assertStringContainsString('1 torrent found', $this->search(['search' => 'zebra one two three four']));
        $this->assertStringContainsString('1 torrent found', $this->search(['search' => 'zebra %']));
    }

    public function test_query_stays_editable_without_double_escaping(): void
    {
        $html = $this->search(['search' => 'rock & <b>roll</b>']);

        $this->assertStringContainsString('name="search" type="text" value="rock &amp; &lt;b&gt;roll&lt;/b&gt;"', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringContainsString('class="nxm-empty"', $html);
    }

    public function test_page_links_keep_apostrophes(): void
    {
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->torrent("Guns N' Roses ".$name);
        }

        $html = $this->search(['search' => "n' roses"]);

        $this->assertStringContainsString('3 torrents found', $html);
        $this->assertStringContainsString('search=n%27%20roses&amp;', $html);
    }

    public function test_indexed_search_ignores_saved_filters_and_keeps_the_default_mode_in_page_links(): void
    {
        $this->enableMeiliSearch();
        $this->user->notifs = '[cat1][inclbookmarked=1][incldead=2]';
        $this->user->save();
        $meili = Mockery::mock(MeiliSearchRepositoryInterface::class);
        $meili->shouldReceive('search')->once()->withArgs(static fn (array $params): bool => $params['ignore_user_settings'] === true
            && (int) $params['incldead'] === 0)
            ->andReturn(['total' => 3, 'list' => []]);
        $this->app->instance(MeiliSearchRepositoryInterface::class, $meili);

        $this->assertStringContainsString('search_mode=2&amp;', $this->search(['search' => 'zebra']));
    }

    public function test_tag_filter_uses_sql_because_tags_are_not_indexed(): void
    {
        $this->enableMeiliSearch();
        $meili = Mockery::mock(MeiliSearchRepositoryInterface::class);
        $meili->shouldNotReceive('search');
        $this->app->instance(MeiliSearchRepositoryInterface::class, $meili);
        $tagged = Torrent::withoutEvents(fn (): Torrent => $this->torrent('Zebra Tagged'));
        Torrent::withoutEvents(fn (): Torrent => $this->torrent('Zebra Plain'));
        $tagId = (int) DB::table('tags')->insertGetId(['name' => 'Zebra Tag', 'color' => '#fff', 'priority' => 1, 'mode' => 0]);
        DB::table('torrent_tags')->insert(['torrent_id' => $tagged->id, 'tag_id' => $tagId]);

        $html = $this->search(['search' => 'zebra', 'tag_id' => (string) $tagId]);

        $this->assertStringContainsString('1 torrent found', $html);
        $this->assertStringContainsString('Zebra Tagged', $html);
        $this->assertStringNotContainsString('Zebra Plain', $html);
    }

    private function enableMeiliSearch(): void
    {
        SettingsState::instance()->settings['meilisearch'] = ['enabled' => 'yes', 'default_search_mode' => '2'];
    }

    /**
     * @param  array<string, string>  $query
     */
    private function search(array $query): string
    {
        $response = $this->withNexusCookie($this->user)->get('/web/search?'.http_build_query($query));
        $response->assertOk();

        return (string) $response->getContent();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function torrent(string $name, array $attributes = []): Torrent
    {
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create($attributes + [
            'name' => $name,
            'category' => $this->categoryId,
            'owner' => $this->user->id,
            'visible' => 1,
            'banned' => 0,
            'anonymous' => 0,
            'approval_status' => 1,
        ]);

        return $torrent;
    }
}
