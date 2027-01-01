<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Forum;
use App\Models\Post;
use App\Models\Topic;
use App\Support\RowLocks;
use Illuminate\Support\Facades\DB;

/**
 * Topic moderation repository: move/delete and moderator flag mutations
 * (lock, sticky, highlight) for forum topics.
 */
class TopicModerationRepository extends BaseRepository
{
    /**
     * Audit F2: the move is serialized on the topic row and the forum
     * counters shift only when the topic actually transitions. The post
     * count is re-read inside the lock — the caller's snapshot is stale
     * under any interleaving, and a repeated move must not decrement the
     * source forum twice.
     */
    public function moveTopic(int $topicid, int $newForumid): bool
    {
        $sourceForumid = (is_numeric($v = Topic::query()->where('id', $topicid)->value('forumid')) ? (int) $v : 0);

        return DB::transaction(function () use ($topicid, $newForumid, $sourceForumid) {
            RowLocks::acquire(['forums' => [$sourceForumid, $newForumid], 'topics' => $topicid]);
            $topic = Topic::query()->where('id', $topicid)->lockForUpdate()->first(['id', 'forumid']);
            if ($topic === null) {
                return false;
            }
            $oldForumid = (int) $topic->forumid;
            if ($oldForumid === $newForumid) {
                return true;
            }

            $postCount = (int) Post::query()->where('topicid', $topicid)->count();

            Topic::query()->where('id', $topicid)->update(['forumid' => $newForumid]);
            Forum::query()->where('id', $oldForumid)->update(['topiccount' => DB::raw('GREATEST(CAST(topiccount AS SIGNED) - 1, 0)')]);
            DB::update(
                'UPDATE `forums` SET `postcount` = GREATEST(CAST(`postcount` AS SIGNED) - ?, 0) WHERE `id` = ?',
                [$postCount, $oldForumid]
            );
            Forum::query()->where('id', $newForumid)->increment('topiccount');
            Forum::query()->where('id', $newForumid)->increment('postcount', $postCount);

            return true;
        }, RowLocks::ATTEMPTS);
    }

    /**
     * Audit F2/F7: returns false when the topic is already gone so the
     * caller can skip the bonus revocation — a repeated delete must not
     * decrement the forum counters (or charge the author) twice. The post
     * count is re-read inside the topic lock.
     */
    public function deleteTopic(int $topicid): bool
    {
        // Lock ordering (RowLocks: users → forums → topics → …): posting
        // paths acquire the forum row before touching the topic. Deletion
        // taking the topic first and the forum last inverts that order and
        // deadlocks against concurrent replies — lock the forum first.
        $forumid = (is_numeric($v = Topic::query()->where('id', $topicid)->value('forumid')) ? (int) $v : 0);
        if ($forumid === 0) {
            return false;
        }

        return DB::transaction(function () use ($topicid, $forumid) {
            Forum::query()->where('id', $forumid)->lockForUpdate()->first(['id']);

            $topic = Topic::query()->where('id', $topicid)->lockForUpdate()->first(['id', 'forumid']);
            if ($topic === null) {
                return false;
            }
            $postCount = (int) Post::query()->where('topicid', $topicid)->count();

            Topic::query()->where('id', $topicid)->delete();
            Post::query()->where('topicid', $topicid)->delete();
            DB::table('readposts')->where('topicid', $topicid)->delete();
            Forum::query()->where('id', $forumid)->update(['topiccount' => DB::raw('GREATEST(CAST(topiccount AS SIGNED) - 1, 0)')]);
            DB::update(
                'UPDATE `forums` SET `postcount` = GREATEST(CAST(`postcount` AS SIGNED) - ?, 0) WHERE `id` = ?',
                [$postCount, $forumid]
            );

            return true;
        }, 3);
    }

    public function updateTopicLocked(int $topicid, bool $locked): bool
    {
        return (bool) Topic::query()->where('id', $topicid)->update(['locked' => $locked]);
    }

    public function updateTopicSticky(int $topicid, bool $sticky): bool
    {
        return (bool) Topic::query()->where('id', $topicid)->update(['sticky' => $sticky]);
    }

    public function updateTopicHighlight(int $topicid, int $color): bool
    {
        return (bool) Topic::query()->where('id', $topicid)->update(['hlcolor' => $color]);
    }
}
