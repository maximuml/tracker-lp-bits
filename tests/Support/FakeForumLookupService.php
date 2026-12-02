<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ForumLookupServiceInterface;
use App\Support\Locale;

final class FakeForumLookupService implements ForumLookupServiceInterface
{
    public function picFolder(?string $langFolder = null): string
    {
        return '/pic/forum_pic/'.($langFolder ?? Locale::currentLangDir());
    }

    public function moderators(int $forumId, bool $plainText = true): string
    {
        return '';
    }
}
