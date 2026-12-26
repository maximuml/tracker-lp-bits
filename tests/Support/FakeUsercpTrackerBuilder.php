<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\UsercpTrackerBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\Support\Html\SafeHtml;
use App\ViewModels\Search\SearchCategoryTableViewModel;
use App\ViewModels\Usercp\UsercpTrackerSection;

final class FakeUsercpTrackerBuilder implements UsercpTrackerBuilderInterface
{
    /** @var list<array{actorId: int}> */
    private array $calls = [];

    public function build(ActorContext $actor): UsercpTrackerSection
    {
        $this->calls[] = ['actorId' => $actor->id];

        return new UsercpTrackerSection(
            formId: 'fake-tracker',
            showEmailNotify: false,
            pmnotif: false,
            emailnotif: false,
            categoriesTable: new SearchCategoryTableViewModel(null, []),
            incldead: 0,
            specialState: 0,
            inclbookmarked: 0,
            promotionOptionsHtml: SafeHtml::fromPlainText(''),
            stylesheetOptions: [],
            currentStylesheet: 0,
            themeOptions: [],
            currentTheme: '',
            fontsize: 'medium',
            langOptions: [],
            currentLangId: 0,
            pmnum: 0,
            showShoutbox: false,
            sbnum: 0,
            sbrefresh: 0,
            showdescription: false,
            showcomment: false,
            timetype: 'timeadded',
            torrentsperpage: 0,
            tooltip: 'off',
            appendsticky: false,
            appendnew: false,
            appendpromotion: 'none',
            dlicon: false,
            bmicon: false,
            showcomnum: false,
            showlastcom: false,
            showTooltipSetting: false,
        );
    }

    /** @return list<array{actorId: int}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
