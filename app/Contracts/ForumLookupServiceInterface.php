<?php

declare(strict_types=1);

namespace App\Contracts;

interface ForumLookupServiceInterface
{
    public function picFolder(?string $langFolder = null): string;

    public function moderators(int $forumId, bool $plainText = true): string;
}
