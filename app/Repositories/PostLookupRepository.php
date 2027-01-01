<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Post lookups: shaped single-post reads for compose/edit/moderation views.
 */
class PostLookupRepository extends BaseRepository
{
    public function postExists(int $id): ?int
    {
        $post = Post::query()->where('id', $id)->first(['topicid']);

        return $post ? (int) $post->topicid : null;
    }

    /**
     * @return array{topicid: int, body: string, userid: int, username: string, topic_subject: string|null}|null
     */
    public function getPostForQuote(int $id): ?array
    {
        $post = Post::query()->where('id', $id)->first(['topicid', 'body', 'userid']);
        if (! $post) {
            return null;
        }
        $topic = Topic::query()->where('id', $post->topicid)->first(['subject']);
        $username = User::query()->where('id', $post->userid)->value('username');

        return [
            'topicid' => (int) $post->topicid,
            'body' => (string) $post->body,
            'userid' => (int) $post->userid,
            'username' => is_string($username) ? $username : '',
            'topic_subject' => $topic !== null && is_string($topic->subject) ? $topic->subject : null,
        ];
    }

    /**
     * @return array{topicid: int, body: string, firstpost: int, topic_subject: string|null, is_first_post: bool}|null
     */
    public function getPostForEdit(int $id): ?array
    {
        $post = Post::query()->where('id', $id)->first(['topicid', 'body']);
        if (! $post) {
            return null;
        }
        $topicid = is_numeric($post->topicid ?? null) ? (int) $post->topicid : 0;
        $minId = Post::query()->where('topicid', $topicid)->min('id');
        $firstpost = is_numeric($minId) ? (int) $minId : 0;
        $topic = Topic::query()->where('id', $topicid)->first(['subject']);

        return [
            'topicid' => $topicid,
            'body' => (string) $post->body,
            'firstpost' => $firstpost,
            'topic_subject' => $topic !== null && is_string($topic->subject) ? $topic->subject : null,
            'is_first_post' => $firstpost == $id,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPostWithTopic(int $postid): ?array
    {
        $post = Post::query()->where('id', $postid)->first(['userid', 'topicid']);
        if (! $post) {
            return null;
        }
        $topic = Topic::query()->where('id', $post->topicid)->first(['locked']);

        return [
            'userid' => (int) $post->userid,
            'topicid' => (int) $post->topicid,
            'locked' => $topic ? $topic->locked : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPostEditInfo(int $postid): ?array
    {
        $post = Post::query()->where('id', $postid)->first(['topicid']);
        if (! $post) {
            return null;
        }
        $topicid = is_numeric($post->topicid ?? null) ? (int) $post->topicid : 0;
        $topic = Topic::query()->where('id', $topicid)->first(['forumid']);
        $minId = Post::query()->where('topicid', $topicid)->min('id');
        $firstpost = is_numeric($minId) ? (int) $minId : 0;

        return [
            'topicid' => $topicid,
            'forumid' => $topic ? (int) $topic->forumid : 0,
            'is_first_post' => $firstpost == $postid,
        ];
    }

    public function getPost(int $id): ?Post
    {
        return Post::query()->where('id', $id)->first();
    }

    public function getPostWithUser(int $id): ?Post
    {
        return Post::query()->with('user')->where('id', $id)->first();
    }

    public function getPreviousPostId(int $topicid, int $postid): ?int
    {
        $id = Post::query()
            ->where('topicid', $topicid)
            ->where('id', '<', $postid)
            ->orderByDesc('id')
            ->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    public function getPostOrFail(int $id): Post
    {
        return Post::query()->findOrFail($id);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPostArrayById(int $id): ?array
    {
        $post = Post::query()->where('id', $id)->first();

        return $post ? $post->toArray() : null;
    }

    /**
     * Batched counterpart of {@see findPostArrayById()}.
     *
     * @param  array<int>  $ids
     * @return array<int, array<string, mixed>> map of post id to row array
     */
    public function findPostArraysByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> */
        return Post::query()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id')
            ->map(static fn (Post $post): array => $post->getAttributes())
            ->all();
    }
}
