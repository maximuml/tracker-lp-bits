<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\UsercpLookupRepositoryInterface;
use App\Enums\BitbucketPublic;
use App\Models\Comment;
use App\Models\Post;
use Illuminate\Support\Facades\DB;

/**
 * Usercp lookup repository: read-only dropdown options and per-user
 * stat counts used to build the user control panel pages.
 */
final class UsercpLookupRepository extends BaseRepository implements UsercpLookupRepositoryInterface
{
    public function getCommentCount(int $userId): int
    {
        return (int) Comment::query()->where('user', $userId)->count();
    }

    public function getForumPostCount(int $userId): int
    {
        return (int) Post::query()->where('userid', $userId)->count();
    }

    public function getTotalPostCount(): int
    {
        return (int) Post::query()->count();
    }

    public function getTopicPostCount(int $topicId): int
    {
        return (int) Post::query()->where('topicid', $topicId)->count();
    }

    /**
     * @param  array<int, int>  $topicIds
     * @return array<int, int> map of topic id to post count
     */
    public function getTopicPostCounts(array $topicIds): array
    {
        $topicIds = array_values(array_unique(array_filter(array_map('intval', $topicIds))));
        if ($topicIds === []) {
            return [];
        }

        /** @var array<int, int> */
        return Post::query()
            ->whereIn('topicid', $topicIds)
            ->selectRaw('topicid, COUNT(*) as cnt')
            ->groupBy('topicid')
            ->pluck('cnt', 'topicid')
            ->map(fn (mixed $cnt): int => is_numeric($cnt) ? (int) $cnt : 0)
            ->all();
    }

    /**
     * @return array<int, array{id: int, userid: int, subject: string, lastpost: int|null, views: int}>
     */
    public function getReadTopics(int $userId, int $limit = 5): array
    {
        return DB::table('readposts')
            ->join('topics', 'topics.id', '=', 'readposts.topicid')
            ->where('readposts.userid', $userId)
            ->orderByDesc('readposts.id')
            ->limit($limit)
            ->get(['topics.id as id', 'topics.userid', 'topics.subject', 'topics.lastpost', 'topics.views'])
            ->map(function (\stdClass $row): array {
                /** @var array{id: int, userid: int, subject: string, lastpost: int|null, views: int} */
                return (array) $row;
            })
            ->all();
    }

    /**
     * @return array<int, object{id: int|string, name: string}>
     */
    public function getCountryOptions(): array
    {
        /** @var array<int, object{id: int|string, name: string}> */
        return DB::table('countries')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->all();
    }

    public function countBitbucket(): int
    {
        return (int) DB::table('bitbucket')->count();
    }

    /**
     * @return list<\stdClass>
     */
    public function listBitbucket(int $offset, int $limit): array
    {
        return array_values(DB::table('bitbucket')
            ->orderByDesc('added')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->all());
    }

    /**
     * @return array<int, object{id: int|string, name: string}>
     */
    public function getBitbucketOptions(): array
    {
        /** @var array<int, object{id: int|string, name: string}> */
        return DB::table('bitbucket')
            ->where('public', BitbucketPublic::YES->value)
            ->get()
            ->all();
    }

    public function countryExists(int $countryId): bool
    {
        return DB::table('countries')->where('id', $countryId)->exists();
    }
}
