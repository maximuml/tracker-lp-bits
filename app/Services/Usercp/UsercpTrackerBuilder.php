<?php

declare(strict_types=1);

namespace App\Services\Usercp;

use App\Contracts\UsercpTrackerBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\UserAppendPromotion;
use App\Enums\UserFontsize;
use App\Enums\UserTheme;
use App\Enums\UserTimeType;
use App\Enums\UserTooltip;
use App\Repositories\StyleRepository;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Html;
use App\Support\Locale;
use App\Support\RequestValues;
use App\Support\Strings;
use App\ViewModels\Search\SearchCategoryTableFactory;
use App\ViewModels\Usercp\UsercpTrackerSection;

/**
 * Builds the usercp "tracker" browse/settings section.
 */
final class UsercpTrackerBuilder implements UsercpTrackerBuilderInterface
{
    public function __construct(
        private readonly SearchCategoryTableFactory $searchCategoryTableFactory
    ) {}

    public function build(ActorContext $actor): UsercpTrackerSection
    {
        $showTooltipSetting = SiteConfig::current()->tweak->enableTooltip();
        $browsecatmode = SiteConfig::current()->main->browseCat(1);

        $notifs = Cast::toStr($actor->value('notifs'));
        $specialState = 0;
        for ($i = 7; $i >= 0; $i--) {
            if (str_contains($notifs, "[spstate={$i}]")) {
                $specialState = $i;
                break;
            }
        }

        $categoriesTable = $this->searchCategoryTableFactory->create($browsecatmode, 'yes', '/web/torrents?allsec=1&', '', 3, $notifs, ['section_name' => true]);

        $themeValue = $actor->value('theme');
        $currentTheme = UserTheme::fromStringSafe(is_string($themeValue) ? $themeValue : null)->value;
        $themeOptions = [];
        foreach (UserTheme::cases() as $theme) {
            $themeOptions[$theme->value] = (string) __('usercp.select_theme_'.$theme->value);
        }

        $stylesheetOptions = [];
        foreach (StyleRepository::all() as $id => $row) {
            /** @var array{name?: string} $row */
            $stylesheetOptions[$id] = (string) ($row['name'] ?? $id);
        }

        $currentFolder = Locale::folderFromCookie((string) RequestValues::cookieValue('c_lang_folder', ''), false);
        $siteLanguages = [];
        $currentLangId = 0;
        foreach (Locale::languageList('site_lang', true) as $row) {
            /** @var array{id: int, lang_name: string, site_lang_folder: string} $row */
            $siteLanguages[(int) $row['id']] = (string) $row['lang_name'];
            if ($row['site_lang_folder'] === $currentFolder) {
                $currentLangId = (int) $row['id'];
            }
        }

        $incldead = 1;
        if (preg_match('/\[incldead=(\d)\]/', $notifs, $m)) {
            $incldead = (int) $m[1];
        }
        $inclbookmarked = 0;
        if (preg_match('/\[inclbookmarked=(\d)\]/', $notifs, $m)) {
            $inclbookmarked = (int) $m[1];
        }

        return new UsercpTrackerSection(
            formId: 'form'.Strings::randomCode(6),
            showEmailNotify: SiteConfig::current()->smtp->emailNotify()
                && SiteConfig::current()->smtp->type() !== 'none',
            pmnotif: str_contains($notifs, '[pm]'),
            emailnotif: str_contains($notifs, '[email]'),
            categoriesTable: $categoriesTable,
            incldead: $incldead,
            specialState: $specialState,
            inclbookmarked: $inclbookmarked,
            promotionOptionsHtml: Html::promotionSelection($specialState),
            stylesheetOptions: $stylesheetOptions,
            currentStylesheet: Cast::toInt($actor->value('stylesheet')),
            themeOptions: $themeOptions,
            currentTheme: $currentTheme,
            fontsize: UserFontsize::tryFrom(Cast::toInt($actor->value('fontsize', 1)))?->stringValue() ?? 'medium',
            langOptions: $siteLanguages,
            currentLangId: $currentLangId,
            pmnum: Cast::toInt($actor->value('pmnum')),
            showShoutbox: SiteConfig::current()->main->showShoutbox(),
            sbnum: Cast::toInt($actor->value('sbnum')),
            sbrefresh: Cast::toInt($actor->value('sbrefresh')),
            showdescription: $actor->yes('showdescription'),
            showcomment: $actor->yes('showcomment'),
            timetype: UserTimeType::tryFrom(Cast::toInt($actor->value('timetype', 1)))?->stringValue() ?? 'timealive',
            torrentsperpage: Cast::toInt($actor->value('torrentsperpage')),
            tooltip: UserTooltip::tryFrom(Cast::toInt($actor->value('tooltip', 2)))?->stringValue() ?? 'off',
            appendsticky: $actor->yes('appendsticky'),
            appendnew: $actor->yes('appendnew'),
            appendpromotion: UserAppendPromotion::tryFrom(Cast::toInt($actor->value('appendpromotion', 2)))?->stringValue() ?? 'icon',
            dlicon: $actor->yes('dlicon'),
            bmicon: $actor->yes('bmicon'),
            showcomnum: $actor->yes('showcomnum'),
            showlastcom: ! $actor->no('showlastcom'),
            showTooltipSetting: $showTooltipSetting,
        );
    }
}
