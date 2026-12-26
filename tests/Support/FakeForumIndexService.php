<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ForumIndexServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Repositories\PostRepository;
use App\Repositories\TopicReadStateRepository;
use App\Support\Cache\NexusCache;
use App\ViewModels\Forum\ForumIndexViewModel;

final class FakeForumIndexService implements ForumIndexServiceInterface
{
    private FakeForumIndexReader $reader;

    public function __construct()
    {
        $this->reader = new FakeForumIndexReader;
    }

    public function buildForumsIndex(ActorContext $actor, int $userId): ForumIndexViewModel
    {
        return new ForumIndexViewModel(
            siteName: 'TestSite',
            canManageForums: false,
            sections: [],
            stats: null,
        );
    }

    public function catchUp(): void
    {
        $actor = app(ActorContext::class);
        if ($actor->isGuest()) {
            return;
        }
        app(TopicReadStateRepository::class)->clearReadPosts($actor->id);
        app(NexusCache::class)->forget('user_'.$actor->id.'_last_read_post_list');
        $lastPostId = app(PostRepository::class)->getLastPostId();
        if ($lastPostId) {
            app(PostRepository::class)->updateLastCatchup($actor->id, (int) $lastPostId);
        }
    }

    public function getForumRow(int $forumid = 0): ?array
    {
        return $this->reader->getForumRow($forumid);
    }

    public function getLastReadPostId(int $topicid, ActorContext $actor): int
    {
        return $this->reader->getLastReadPostId($topicid, $actor);
    }

    public function highlightColorOptions(string $selectColorLabel): array
    {
        return $this->reader->highlightColorOptions($selectColorLabel);
    }
}
