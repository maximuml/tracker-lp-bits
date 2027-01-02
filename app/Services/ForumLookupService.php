<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ForumLookupServiceInterface;
use App\Repositories\ForumModRepository;
use App\Support\Cache\NexusCache;
use App\Support\Html\SafeHtml;
use App\Support\Locale;
use App\Support\State\ForumState;
use App\Support\UserDisplay;

/**
 * Cached forum data lookups drained out of `Support\Forum` —
 * backs `get_forum_moderators` and `get_forum_pic_folder`.
 */
final class ForumLookupService implements ForumLookupServiceInterface
{
    public function __construct(
        private readonly ForumModRepository $forumModRepository,
        private readonly ?NexusCache $cache,
        private readonly ForumState $forumState,
    ) {}

    /**
     * Return the relative forum-picture folder path.
     *
     * Mirrors `get_forum_pic_folder()`.
     */
    public function picFolder(?string $langFolder = null): string
    {
        return '/pic/forum_pic/'.($langFolder ?? Locale::currentLangDir());
    }

    /**
     * Return a comma-separated list of moderators for the given forum.
     *
     * Mirrors `get_forum_moderators()`.
     */
    public function moderators(int $forumId, bool $plainText = true): string
    {
        $userIds = $this->moderatorIds($forumId);
        $names = [];
        foreach ($userIds as $userId) {
            $names[] = $plainText ? UserDisplay::plainUsername($userId) : UserDisplay::username($userId);
        }

        return rtrim(implode(', ', $names), ', ');
    }

    public function moderatorsHtml(int $forumId): ?SafeHtml
    {
        $names = [];
        foreach ($this->moderatorIds($forumId) as $userId) {
            $names[] = UserDisplay::username($userId)->toHtml();
        }
        $html = rtrim(implode(', ', $names), ', ');

        return $html !== '' ? SafeHtml::fromTrustedHtml($html) : null;
    }

    /**
     * @return list<int>
     */
    private function moderatorIds(int $forumId): array
    {
        if ($this->forumState->moderatorsArray === null) {
            $cached = $this->cache !== null ? $this->cache->get('forum_moderator_array') : false;
            if ($cached !== false && is_array($cached)) {
                $this->forumState->moderatorsArray = $cached;
            } else {
                $this->forumState->moderatorsArray = $this->forumModRepository->getModeratorArray();
                if ($this->cache !== null) {
                    $this->cache->put('forum_moderator_array', $this->forumState->moderatorsArray, 86200);
                }
            }
        }

        /** @var list<int> $userIds */
        $userIds = $this->forumState->moderatorsArray[$forumId] ?? [];
        UserDisplay::preload($userIds);

        return $userIds;
    }
}
