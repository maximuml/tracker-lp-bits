<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SetlistLookup;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Transport-layer tests — every external fetch must go through the Http
 * facade so `Http::fake()` intercepts it without network.
 */
#[TestCategory(TestCategory::PURE_UNIT)]
final class SetlistLookupTest extends TestCase
{
    private const SETLIST_MARKDOWN = <<<'MD'
        Title: Linkin Park Setlist at Nürburgring

        # **[Linkin Park](https://www.setlist.fm/setlists/linkin-park.html) Setlist** at [Nürburgring, Germany](https://www.setlist.fm/venue/x.html)

        Jun 7 2024

        ## Setlist

        1. Song One
        2. Song Two
        MD;

    private const SETLIST_URL = 'https://www.setlist.fm/setlist/linkin-park/2024/rock-im-park-12345678.html';

    public function test_from_url_rejects_non_setlist_hosts_without_fetching(): void
    {
        Http::fake();

        $result = SetlistLookup::fromUrl('https://evil.example/x');

        $this->assertFalse($result['success']);
        $this->assertSame('Only setlist.fm URLs are supported.', $result['error']);
        Http::assertNothingSent();
    }

    public function test_from_url_fetches_through_jina_and_parses(): void
    {
        Http::fake(['*' => Http::response(self::SETLIST_MARKDOWN)]);

        $result = SetlistLookup::fromUrl(self::SETLIST_URL);

        $this->assertTrue($result['success']);
        $this->assertSame('Linkin Park', $result['data']['artist']);
        $this->assertSame('2024-06-07', $result['data']['date']);
        $this->assertSame(['Song One', 'Song Two'], array_column($result['data']['sets'][0]['songs'], 'name'));

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://r.jina.ai/http://www.setlist.fm/setlist/')
            && $r->hasHeader('User-Agent'));
        Http::assertSentCount(1);
    }

    public function test_from_url_surfaces_fetch_failure(): void
    {
        Http::fake(['*' => Http::response('Server Error', 500)]);

        $result = SetlistLookup::fromUrl(self::SETLIST_URL);

        $this->assertFalse($result['success']);
        $this->assertSame('Could not fetch setlist page.', $result['error']);
    }

    public function test_from_torrent_name_uses_pooled_fetches(): void
    {
        Http::fake([
            'r.jina.ai/*linkinpedia.com/wiki/*' => Http::response('Title: Live:20240607 - Linkinpedia'),
            'r.jina.ai/*search*' => Http::response('[Linkin Park](https://www.setlist.fm/setlist/linkin-park/2024/rock-im-park-12345678.html)'),
            'r.jina.ai/*setlist*' => Http::response(self::SETLIST_MARKDOWN),
            '*' => Http::response('', 404),
        ]);

        $result = SetlistLookup::fromTorrentName('Linkin Park - Nürburg, Germany, Rock im Park (07.06.2024)');

        $this->assertTrue($result['success']);
        $this->assertSame('Linkin Park', $result['data']['artist']);

        // All five Linkinpedia suffix candidates went out in one batch.
        $this->assertSame(5, count(Http::recorded(
            fn (Request $r) => str_contains($r->url(), 'linkinpedia.com/wiki/Live'),
        )));
        $this->assertGreaterThan(0, count(Http::recorded(
            fn (Request $r) => str_contains($r->url(), 'search?query='),
        )));
    }

    public function test_from_torrent_name_prefers_linkinpedia_when_show_page_exists(): void
    {
        $linkinpediaMarkdown = <<<'MD'
            Title: Linkin Park Live - 2024.09.11 - Inglewood, CA, United States - Linkinpedia

            Country:

            United States

            City:

            Inglewood

            State:

            California

            Venue:

            Kia Forum

            ## Setlist

            Act 1[Inception Intro A](https://linkinpedia.com/wiki/Inception_Intro_A)_w/ "Castle Of Glass" Vocals_
            1.[Somewhere I Belong](https://linkinpedia.com/wiki/Somewhere_I_Belong)_Short Intro_
            2.[Crawling](https://linkinpedia.com/wiki/Crawling)
            Act 2[Creation Intro A](https://linkinpedia.com/wiki/Creation_Intro_A)
            3.[The Catalyst](https://linkinpedia.com/wiki/The_Catalyst)

            _Other_(2)*   _Crawling_

            ## Show Notes
            MD;

        Http::fake([
            'r.jina.ai/*linkinpedia.com/wiki/*' => Http::response($linkinpediaMarkdown),
            '*' => Http::response('', 404),
        ]);

        $result = SetlistLookup::fromTorrentName('Linkin Park - Inglewood, CA, USA, Kia Forum (11.09.2024)');

        $this->assertTrue($result['success']);
        $this->assertSame('Linkin Park', $result['data']['artist']);
        $this->assertSame('Kia Forum, Inglewood, California, United States', $result['data']['venue']);
        $this->assertSame('https://linkinpedia.com/wiki/Live:20240911', $result['data']['source']);
        $this->assertCount(2, $result['data']['sets']);
        $this->assertSame('Inception Intro A', $result['data']['sets'][0]['songs'][0]['name']);
        $this->assertSame('Somewhere I Belong', $result['data']['sets'][0]['songs'][1]['name']);
        $this->assertSame('Short Intro', $result['data']['sets'][0]['songs'][1]['note']);

        // The setlist.fm fallback is never consulted when Linkinpedia hits.
        $this->assertSame(0, count(Http::recorded(
            fn (Request $r) => str_contains($r->url(), 'setlist.fm'),
        )));
    }

    public function test_from_torrent_name_returns_error_when_nothing_matches(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $result = SetlistLookup::fromTorrentName('Linkin Park - Nürburg, Germany, Rock im Park (07.06.2024)');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('No setlist found', (string) $result['error']);
    }
}
