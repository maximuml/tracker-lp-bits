<?php

declare(strict_types=1);

namespace App\Services\Usercp;

use App\Contracts\UsercpForumBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\UserClickTopic;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Strings;
use App\ViewModels\Usercp\UsercpForumSection;

/**
 * Builds the usercp "forum" settings section.
 */
final class UsercpForumBuilder implements UsercpForumBuilderInterface
{
    public function build(ActorContext $actor): UsercpForumSection
    {
        return new UsercpForumSection(
            formId: 'form'.Strings::randomCode(6),
            showTooltipSetting: SiteConfig::current()->tweak->enableTooltip(),
            topicsPerPage: Cast::toInt($actor->value('topicsperpage')),
            postsPerPage: Cast::toInt($actor->value('postsperpage')),
            avatars: $actor->yes('avatars'),
            signatures: $actor->yes('signatures'),
            showLastPost: $actor->yes('showlastpost'),
            clicktopic: UserClickTopic::tryFrom(Cast::toInt($actor->value('clicktopic')))?->stringValue() ?? 'firstpage',
            signature: Cast::toStr($actor->value('signature')),
        );
    }
}
