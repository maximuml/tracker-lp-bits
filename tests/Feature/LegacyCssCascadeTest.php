<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\Style;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Regression for the legacy-chrome stylesheet cascade: theme.css used
 * to be emitted inside headStyles BEFORE css/modern.css, so the base
 * layer stomped the pack palette (Unshatter half-applied on legacy
 * pages), and nxt.css was linked twice. The pack theme now rides the
 * packThemeUrl slot after modern.css on every chrome variant.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class LegacyCssCascadeTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param  list<string>  $needles
     * @return list<int> positions of the given needles inside $html
     */
    private function linkPositions(string $html, array $needles): array
    {
        $positions = [];
        foreach ($needles as $needle) {
            $pos = strpos($html, $needle);
            $this->assertNotFalse($pos, sprintf('stylesheet link "%s" missing from <head>', $needle));
            $positions[] = $pos;
        }

        return $positions;
    }

    public function test_legacy_page_loads_theme_after_modern_css(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['stylesheet' => 5]); // Unshatter

        $response = $this->withNexusCookie($user)->get('/web/faq');
        $response->assertOk();
        $html = (string) $response->getContent();

        [$sprites, $modern, $theme] = $this->linkPositions($html, [
            'styles/sprites.css',
            'css/modern.css',
            'styles/Unshatter/theme.css',
        ]);
        $this->assertLessThan($modern, $sprites, 'sprites.css must precede modern.css');
        $this->assertLessThan($theme, $modern, 'pack theme.css must load AFTER modern.css so its palette wins');
    }

    public function test_legacy_page_classic_uses_modern_css_without_pack_link(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['stylesheet' => 4]); // Classic

        $response = $this->withNexusCookie($user)->get('/web/faq');
        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('css/modern.css', $html);
        $this->assertStringNotContainsString('styles/Classic/theme.css', $html);
        $this->assertStringNotContainsString('forumsprites.css', $html);
    }

    public function test_residual_gif_sprites_are_retired(): void
    {
        $this->assertFileDoesNotExist(public_path('pic/forum_pic/en/forumsprites.css'));
        $this->assertFileDoesNotExist(public_path('pic/forum_pic/en/forum.gif'));
        $this->assertFileDoesNotExist(public_path('styles/icons.gif'));
        $this->assertFileDoesNotExist(resource_path('views/components/support/progress-bar.blade.php'));

        $sprites = file_get_contents(public_path('styles/sprites.css'));
        $this->assertNotFalse($sprites);
        $this->assertStringContainsString('i.hitandrun', $sprites);
        $this->assertStringNotContainsString('img.progbarrest', $sprites);

        $nxt = file_get_contents(resource_path('css/nxt.css'));
        $this->assertNotFalse($nxt);
        $this->assertStringNotContainsString('icons.gif', $nxt);

        $modern = file_get_contents(public_path('css/modern.css'));
        $this->assertNotFalse($modern);
        $this->assertStringContainsString('html[data-theme="dark"] .nxm-main :is(a:link, a:visited):where(:not(.nx-btn))', $modern);
        $this->assertStringContainsString('a.nx-btn--primary:is(:link, :visited, :hover) { color: var(--nxm-on-accent); }', $modern);
    }

    public function test_classic_theme_css_is_retired_into_modern_css(): void
    {
        $this->assertFileDoesNotExist(public_path('styles/Classic/theme.css'));
        $this->assertNull(Style::packThemeCssPath('styles/Classic/'));
        $this->assertSame('styles/Unshatter/theme.css', Style::packThemeCssPath('styles/Unshatter/'));

        foreach ([
            resource_path('views/attachment/index.blade.php'),
            resource_path('views/torrent/approval.blade.php'),
            resource_path('views/shoutbox/index.blade.php'),
        ] as $standaloneView) {
            $blade = file_get_contents($standaloneView);
            $this->assertNotFalse($blade);
            $this->assertStringNotContainsString(".'theme.css'", $blade, $standaloneView.' must use Style::packThemeCssPath()');
        }

        $modern = file_get_contents(public_path('css/modern.css'));
        $this->assertNotFalse($modern);
        foreach (['.codetop', '.codemain', 'ul.menu', 'input.btn2', '.dropmenu', 'table.head, .nx-head', '.free_bg', '.color_bonus'] as $needle) {
            $this->assertStringContainsString($needle, $modern, sprintf('%s missing from modern.css', $needle));
        }
    }

    public function test_nxt_css_is_linked_at_most_once(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['stylesheet' => 5]);

        $response = $this->withNexusCookie($user)->get('/web/faq');
        $response->assertOk();
        $html = (string) $response->getContent();

        $count = substr_count($html, 'nxt.css');
        $this->assertLessThanOrEqual(1, $count, 'nxt.css must not be linked twice in <head>');
        if (file_exists(public_path('css/nxt.css'))) {
            $this->assertSame(1, $count, 'nxt.css must be linked exactly once when built');
            // And it must come after the pack theme (utilities win the cascade).
            $theme = strpos($html, 'styles/Unshatter/theme.css');
            $nxt = strpos($html, 'nxt.css');
            $this->assertNotFalse($theme);
            $this->assertNotFalse($nxt);
            $this->assertLessThan($nxt, $theme, 'nxt.css must stay last in the cascade');
        }
    }
}
