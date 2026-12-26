<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Auth\ActorContext;

interface ForumIndexReaderInterface
{
    /** @return array<int|string, mixed>|null */
    public function getForumRow(int $forumid = 0): ?array;

    public function getLastReadPostId(int $topicid, ActorContext $actor): int;

    /** @return list<array{value: int, label: string}> */
    public function highlightColorOptions(string $selectColorLabel): array;
}
