<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Html\SafeHtml;

interface ForumLookupServiceInterface
{
    public function picFolder(?string $langFolder = null): string;

    public function moderators(int $forumId, bool $plainText = true): string;

    /**
     * Moderator list as safe markup composed of typed `UserDisplay::username()`
     * pieces — the provenance-typed counterpart of {@see moderators()} that
     * lets callers drop their `SafeHtml::fromTrustedHtml()` re-wrap.
     */
    public function moderatorsHtml(int $forumId): ?SafeHtml;
}
