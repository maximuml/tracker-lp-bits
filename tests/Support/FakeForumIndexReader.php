<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ForumIndexReaderInterface;
use App\DTOs\Auth\ActorContext;
use App\Repositories\ForumRepository;
use App\Repositories\TopicReadStateRepository;

final class FakeForumIndexReader implements ForumIndexReaderInterface
{
    public function getForumRow(int $forumid = 0): ?array
    {
        $forums = app(ForumRepository::class)->getForumsList();

        return $forumid === 0 ? $forums : ($forums[$forumid] ?? null);
    }

    public function getLastReadPostId(int $topicid, ActorContext $actor): int
    {
        $ret = app(TopicReadStateRepository::class)->getLastReadPosts($actor->id);
        $lastCatchup = (int) $actor->value('last_catchup', 0);
        if (is_array($ret) && isset($ret[$topicid]) && $lastCatchup < (int) $ret[$topicid]) {
            return (int) $ret[$topicid];
        }

        return $lastCatchup ?: 0;
    }

    public function highlightColorOptions(string $selectColorLabel): array
    {
        return [['value' => 0, 'label' => $selectColorLabel]];
    }
}
