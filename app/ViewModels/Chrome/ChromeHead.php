<?php

declare(strict_types=1);

namespace App\ViewModels\Chrome;

use App\Services\ForumLookupService;
use App\Support\PageLayoutContext;
use App\Support\SearchBox;
use App\Support\Style;
use Illuminate\Support\Facades\App;

/**
 * `<head>` chrome data (ADR 0018): title assembly, html-lang/theme/fontsize
 * attributes, meta tags, per-variant stylesheet and script lists, and the
 * forum pic folder.
 */
final class ChromeHead
{
    /**
     * @param  list<string>  $headStyles
     * @param  list<string>  $headScripts
     */
    private function __construct(
        public readonly string $title,
        public readonly string $locale,
        public readonly string $theme,
        public readonly string $fontSize,
        public readonly string $cspNonce,
        public readonly string $metaKeywords,
        public readonly string $metaDescription,
        public readonly array $headStyles,
        public readonly array $headScripts,
        public readonly string $picFolder,
        public readonly ?string $packThemeUrl,
    ) {}

    public static function load(
        PageLayoutContext $context,
        string $title,
        string $variant,
        string $cspNonce,
        ChromeRepositories $chrome,
    ): self {
        $fullTitle = $title === '' ? $context->siteName : $context->siteName.' :: '.$title;
        if ($context->titleKeywordsTweak !== '') {
            $fullTitle .= ' '.$context->titleKeywordsTweak;
        }
        $fullTitle .= ' - Powered by '.PROJECTNAME;

        [$headStyles, $headScripts, $picFolder, $packThemeUrl] = self::headAssets($context, $chrome, $variant);

        return new self(
            title: $fullTitle,
            locale: str_replace('_', '-', App::getLocale()),
            theme: $context->userTheme(),
            fontSize: $context->userFontSize() ?? 'medium',
            cspNonce: $cspNonce,
            metaKeywords: $context->metaKeywordsTweak,
            metaDescription: $context->metaDescriptionTweak,
            headStyles: $headStyles,
            headScripts: $headScripts,
            picFolder: $picFolder,
            packThemeUrl: $packThemeUrl,
        );
    }

    /**
     * Stylesheets/scripts that the boxed variant needs on top of the
     * shared chrome assets: the user's theme, font size and forum sprites.
     *
     * @return array{0: list<string>, 1: list<string>, 2: string, 3: ?string}
     */
    private static function headAssets(PageLayoutContext $context, ChromeRepositories $chrome, string $variant): array
    {
        $picFolder = app(ForumLookupService::class)->picFolder($context->langDir);
        $cssUpdateDate = $context->cssDateTweak !== '' ? '?'.$context->cssDateTweak : '';

        // Icon-pack stylesheets (category sprites) apply to authenticated
        // non-auth pages where SearchBox::requiredIds() opts in.
        $iconStyles = [];
        if ($variant !== 'auth' && $context->user !== null) {
            $requireSearchBoxIds = SearchBox::requiredIds();
            if ($requireSearchBoxIds !== []) {
                /** @var iterable<int, array{cssfile: string}> $iconRows */
                $iconRows = $chrome->searchBox->listIcon($requireSearchBoxIds);
                foreach ($iconRows as $icon) {
                    $cssfile = trim($icon['cssfile'] ?? '', '/');
                    if ($cssfile !== '') {
                        $iconStyles[] = $cssfile.$cssUpdateDate;
                    }
                }
            }
        }

        $cssUri = Style::cssUri($context->cache, $context->userStylesheet(), $context->defaultStylesheet);
        // Auth pages (/login, /signup, /recover) render none of the legacy
        // sprite icons — skip the 29 KB sprites.css stylesheet there.
        $baseStyles = $variant === 'auth'
            ? []
            : array_merge(['styles/sprites.css'.$cssUpdateDate], $iconStyles);

        // Both boxed and modern chrome share the same cascade order:
        // modern.css carries the Classic base palette and legacy component
        // rules (Classic ships no pack CSS); non-Classic packs (e.g.
        // Unshatter) ride the packThemeUrl slot AFTER modern.css, and
        // nxt.css loads last via head-assets.blade.php.
        $packThemePath = Style::packThemeCssPath($cssUri);
        $packThemeUrl = $packThemePath !== null
            ? $packThemePath.$cssUpdateDate
            : null;

        return [
            $baseStyles,
            [],
            $picFolder,
            $packThemeUrl,
        ];
    }
}
