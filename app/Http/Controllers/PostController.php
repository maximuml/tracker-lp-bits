<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\BonusLedgerServiceInterface;
use App\Contracts\Repositories\ForumRepositoryInterface;
use App\Contracts\Repositories\PostRepositoryInterface;
use App\DTOs\Forum\ListPostsDto;
use App\DTOs\Forum\StorePostDto;
use App\DTOs\Forum\UpdatePostDto;
use App\Enums\BusinessType;
use App\Enums\Permission\PermissionEnum;
use App\Http\Resources\PostResource;
use App\Models\Forum;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Repositories\PostLookupRepository;
use App\Repositories\TopicRepository;
use App\Services\ForumAccessService;
use App\Support\Config\SiteConfig;
use App\Support\CurrentUser;
use App\Support\ForumFlood;
use App\Support\RowLocks;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostController extends Controller
{
    public function __construct(
        private readonly ForumRepositoryInterface $forumRepository,
        private readonly PostRepositoryInterface $postRepository,
        private readonly PostLookupRepository $postLookupRepository,
        private readonly TopicRepository $topicRepository,
        private readonly CurrentUser $currentUser,
        private readonly ForumAccessService $forumAccess,
        private readonly BonusLedgerServiceInterface $bonusLedger,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function index(Request $request, Topic $topic): array
    {
        $this->setContextUser();

        $forum = $topic->forum;
        if (! $forum instanceof Forum || ! $this->canRead($forum)) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        $dto = ListPostsDto::fromRequest($request);
        $posts = $this->postRepository->getTopicPosts((int) $topic->id, null, $dto->offset(), $dto->perPage);

        return $this->success(PostResource::collection($posts));
    }

    /**
     * @return array<string, mixed>
     */
    public function store(Request $request, Topic $topic): array
    {
        $this->setContextUser();

        $user = Auth::user();
        if (! $user instanceof User) {
            abort(401);
        }

        // Same per-user posting kill-switch the legacy forum path enforces
        // (ForumService::handlePost) — staff toggle `forumpost` off via
        // moderation; without this check the REST API bypassed it.
        if (! $user->forumpost) {
            throw ValidationException::withMessages(['post' => [__('forums.std_permission_denied')]]);
        }

        $forum = $topic->forum;
        if (! $forum instanceof Forum || ! $this->canRead($forum) || ! $this->canWrite($forum)) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        if ($topic->locked && ! $this->canModerate($topic)) {
            throw ValidationException::withMessages(['topic' => ['Topic is locked.']]);
        }

        // Same 10-second flood window the legacy forum path enforces
        // (ForumService) — moderators bypass it.
        if (! Permission::can(PermissionEnum::POST_MANAGE, $user)) {
            $lastPost = $user->last_post;
            $lastPostTs = $lastPost instanceof CarbonInterface ? $lastPost->getTimestamp() : (is_string($lastPost) && $lastPost !== '' ? strtotime($lastPost) : 0);
            $timenow = defined('TIMENOW') ? (int) constant('TIMENOW') : time();
            if ($lastPostTs > ($timenow - 10)) {
                $secs = 10 - ($timenow - $lastPostTs);
                throw ValidationException::withMessages(['post' => [__('forums.std_post_flooding').$secs.(__('forums.std_seconds_before_making'))]]);
            }
        }

        $dto = StorePostDto::fromRequest($request);

        // Legacy parity: every forum reply earns the makepost bonus
        // (ForumService::handlePost), and destroy() revokes it.
        $makepostBonus = SiteConfig::current()->bonus->makePost();
        $date = now()->toDateTimeString();
        $postId = DB::transaction(function () use ($topic, $forum, $user, $dto, $date, $makepostBonus): int {
            RowLocks::acquire(['users' => (int) $user->id, 'forums' => (int) $forum->id, 'topics' => (int) $topic->id]);
            $wait = Permission::can(PermissionEnum::POST_MANAGE, $user) ? 0 : ForumFlood::secondsLeft((int) $user->id);
            if ($wait > 0) {
                throw ValidationException::withMessages(['post' => [__('forums.std_post_flooding').$wait.__('forums.std_seconds_before_making')]]);
            }
            $postId = $this->postRepository->createPost((int) $topic->id, (int) $user->id, $dto->body, $date);

            $this->bonusLedger->award((int) $user->id, $makepostBonus, BusinessType::FORUM_POST_BONUS, 'Make post');

            $this->topicRepository->setTopicLastPost((int) $topic->id, $postId);
            $this->forumRepository->incrementForumPostCount((int) $forum->id);
            $this->postRepository->updateUserLastPost((int) $user->id, $date);

            return $postId;
        }, RowLocks::ATTEMPTS);

        $post = $this->postLookupRepository->getPostOrFail($postId);
        $post->load('user');

        return $this->success(new PostResource($post), 'Post created');
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Topic $topic, Post $post): array
    {
        $this->setContextUser();

        if ((int) $post->topicid !== (int) $topic->id) {
            abort(404);
        }

        $forum = $topic->forum;
        if (! $forum instanceof Forum || ! $this->canRead($forum)) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        $post->load('user');

        return $this->success(new PostResource($post));
    }

    /**
     * @return array<string, mixed>
     */
    public function update(Request $request, Topic $topic, Post $post): array
    {
        $this->setContextUser();

        $user = Auth::user();
        if (! $user instanceof User) {
            abort(401);
        }

        if ((int) $post->topicid !== (int) $topic->id) {
            abort(404);
        }

        $forum = $topic->forum;
        if (! $forum instanceof Forum || ! $this->canRead($forum)) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        // Legacy parity: editing inside a locked topic requires
        // moderation rights (ForumService::handlePost applies the same
        // TopicPolicy::reply gate to the edit path).
        if ($topic->locked && ! $this->canModerate($topic)) {
            throw ValidationException::withMessages(['topic' => ['Topic is locked.']]);
        }

        if (! $this->canEdit($post, $topic)) {
            throw ValidationException::withMessages(['post' => ['Permission denied.']]);
        }

        $dto = UpdatePostDto::fromRequest($request);

        $date = now()->toDateTimeString();
        DB::transaction(function () use ($post, $topic, $dto, $date, $user): void {
            $this->postRepository->updatePostBody((int) $post->id, $dto->body, $date, (int) $user->id);

            $postInfo = $this->postLookupRepository->getPostEditInfo((int) $post->id);
            if ($dto->subject !== null && $dto->subject !== '' && ! empty($postInfo['is_first_post'])) {
                $topic->update(['subject' => $dto->subject]);
            }
        });

        $post->refresh()->load('user');

        return $this->success(new PostResource($post), 'Post updated');
    }

    /**
     * @return array<string, mixed>
     */
    public function destroy(Topic $topic, Post $post): array
    {
        $this->setContextUser();

        $user = Auth::user();
        if (! $user instanceof User) {
            abort(401);
        }

        if ((int) $post->topicid !== (int) $topic->id) {
            abort(404);
        }

        $forum = $topic->forum;
        if (! $forum instanceof Forum || ! $this->canRead($forum)) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        $isOwner = (int) $post->userid === (int) $user->id;
        if (! $this->canModerate($topic) && ! ($isOwner && $this->canWrite($forum))) {
            throw ValidationException::withMessages(['post' => ['Permission denied.']]);
        }

        if ($this->postLookupRepository->getPreviousPostId((int) $topic->id, (int) $post->id) === null) {
            throw ValidationException::withMessages(['post' => ['Cannot delete the first post of a topic.']]);
        }

        // Legacy parity: deleting a reply claws back the makepost bonus
        // the author earned (ForumModerationService::deletePost).
        $makepostBonus = SiteConfig::current()->bonus->makePost();
        $deleted = DB::transaction(function () use ($topic, $post, $makepostBonus): bool {
            if (! $this->postRepository->deletePost((int) $post->id, (int) $topic->id, (int) $topic->forumid)) {
                return false;
            }
            $this->topicRepository->updateTopicLastPost((int) $topic->id);
            $this->bonusLedger->revoke((int) $post->userid, $makepostBonus, BusinessType::BONUS_REVERSAL, 'Make post bonus revoked');

            return true;
        });
        if (! $deleted) {
            abort(404);
        }

        return $this->success(['success' => true], 'Post deleted');
    }

    private function setContextUser(): void
    {
        $user = Auth::user();
        if ($user instanceof User) {
            $this->currentUser->promote($user);
        }
    }

    private function canRead(Forum $forum): bool
    {
        $user = Auth::user();
        $class = $user instanceof User ? (int) $user->class : 0;

        return $class >= (int) $forum->minclassread;
    }

    private function canWrite(Forum $forum): bool
    {
        $user = Auth::user();
        $class = $user instanceof User ? (int) $user->class : 0;

        return $class >= (int) $forum->minclasswrite;
    }

    private function canModerate(Topic $topic): bool
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return false;
        }

        return $this->forumAccess->isModerator((int) $topic->id, 'topic')
            || Permission::can(PermissionEnum::POST_MANAGE, $user);
    }

    private function canEdit(Post $post, Topic $topic): bool
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return false;
        }

        if ($this->canModerate($topic)) {
            return true;
        }

        $forum = $topic->forum;

        return (int) $post->userid === (int) $user->id && $forum instanceof Forum && $this->canWrite($forum);
    }
}
