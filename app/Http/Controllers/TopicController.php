<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\BonusLedgerServiceInterface;
use App\Contracts\Repositories\ForumRepositoryInterface;
use App\Contracts\Repositories\PostRepositoryInterface;
use App\DTOs\Forum\ListTopicsDto;
use App\DTOs\Forum\StoreTopicDto;
use App\DTOs\Forum\UpdateTopicDto;
use App\Enums\BusinessType;
use App\Enums\Permission\PermissionEnum;
use App\Http\Resources\TopicResource;
use App\Models\Forum;
use App\Models\Topic;
use App\Models\User;
use App\Repositories\TopicRepository;
use App\Services\ForumAccessService;
use App\Services\ForumCounters;
use App\Services\ForumModerationService;
use App\Support\Config\SiteConfig;
use App\Support\CurrentUser;
use App\Support\RowLocks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TopicController extends Controller
{
    public function __construct(
        private readonly ForumRepositoryInterface $forumRepository,
        private readonly PostRepositoryInterface $postRepository,
        private readonly TopicRepository $topicRepository,
        private readonly CurrentUser $currentUser,
        private readonly ForumAccessService $forumAccess,
        private readonly BonusLedgerServiceInterface $ledger,
        private readonly ForumModerationService $forumModerationService,
        private readonly ForumCounters $forumCounters,
    ) {}

    /**
     * Display a listing of the resource.
     *
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        $dto = ListTopicsDto::fromRequest($request);
        $user = Auth::user();
        $class = $user instanceof User ? (int) $user->class : 0;
        $list = $this->topicRepository->listForIndex($dto->forumId, $class);
        $resource = TopicResource::collection($list);

        return $this->success($resource);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return array<string, mixed>
     */
    public function store(Request $request): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(401);
        }

        $this->currentUser->promote($user);

        $dto = StoreTopicDto::fromRequest($request);

        $forum = $this->forumRepository->getForumOrFail($dto->forumId);
        if ((int) $user->class < (int) $forum->minclassread || (int) $user->class < (int) $forum->minclasscreate) {
            throw ValidationException::withMessages(['forum' => ['Permission denied.']]);
        }

        // Audit5 F8: the web channel writes topic+post+counters+bonus in
        // one transaction (ForumPostingService) — the API channel wrote
        // them stepwise and never awarded the bonus. Same shape here.
        $date = now()->toDateTimeString();
        [$topicId, $postId] = DB::transaction(function () use ($user, $forum, $dto, $date) {
            RowLocks::acquire(['users' => (int) $user->id, 'forums' => (int) $forum->id]);
            $topicId = $this->topicRepository->createTopic((int) $user->id, (int) $forum->id, $dto->subject);
            $postId = $this->postRepository->createPost($topicId, (int) $user->id, $dto->body, $date);

            $this->topicRepository->updateTopicFirstLastPost($topicId, $postId);
            $this->forumRepository->incrementForumTopicCount((int) $forum->id);
            $this->forumRepository->incrementForumPostCount((int) $forum->id);
            $this->postRepository->updateUserLastPost((int) $user->id, $date);

            $starttopicBonus = SiteConfig::current()->bonus->startTopic();
            $this->ledger->award((int) $user->id, (float) $starttopicBonus, BusinessType::FORUM_TOPIC_BONUS, 'Start topic');

            return [$topicId, $postId];
        }, RowLocks::ATTEMPTS);

        $this->forumCounters->invalidate((int) $forum->id, $topicId, (int) $user->id);

        $topic = $this->topicRepository->getTopicById($topicId);

        return $this->success(new TopicResource($topic->load('user', 'firstPost', 'lastPost')), 'Topic created');
    }

    /**
     * Display the specified resource.
     *
     * @return array<string, mixed>
     */
    public function show(Topic $topic): array
    {
        // Audit5 N03: the post endpoint already enforces the forum read
        // rule; the topic endpoints leaked the title and first post of
        // hidden forums without it.
        $forum = $topic->forum;
        $user = Auth::user();
        $class = $user instanceof User ? (int) $user->class : 0;
        if (! $forum instanceof Forum || $class < (int) $forum->minclassread) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        $topic->load('user', 'firstPost', 'lastPost');

        return $this->success(new TopicResource($topic));
    }

    /**
     * Update the specified resource in storage.
     *
     * @return array<string, mixed>
     */
    public function update(Request $request, Topic $topic): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(401);
        }

        $this->currentUser->promote($user);

        $dto = UpdateTopicDto::fromRequest($request);

        $canModerate = $this->forumAccess->isModerator((int) $topic->id, 'topic')
            || Permission::can(PermissionEnum::POST_MANAGE, $user);

        if (! $canModerate && ($dto->locked !== null || $dto->sticky !== null || $dto->hlcolor !== null)) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        if ($dto->subject !== null) {
            if (! $canModerate && (int) $topic->userid !== (int) $user->id) {
                throw ValidationException::withMessages(['subject' => ['Permission denied.']]);
            }
            $topic->subject = $dto->subject;
        }

        if ($dto->locked !== null) {
            $topic->locked = (bool) $dto->locked;
        }
        if ($dto->sticky !== null) {
            $topic->sticky = (bool) $dto->sticky;
        }
        if ($dto->hlcolor !== null) {
            $topic->hlcolor = (int) max(0, $dto->hlcolor);
        }

        $topic->save();

        return $this->success(new TopicResource($topic->load('user', 'firstPost', 'lastPost')), 'Topic updated');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @return array<string, mixed>
     */
    public function destroy(Topic $topic): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(401);
        }

        $this->currentUser->promote($user);

        if (! $this->forumAccess->isModerator((int) $topic->id, 'topic') && ! Permission::can(PermissionEnum::POST_MANAGE, $user)) {
            throw ValidationException::withMessages(['topic' => ['Permission denied.']]);
        }

        // Audit5 N21: web and API must run the same deletion path —
        // counter invalidation and start-topic bonus reversal included.
        $this->forumModerationService->deleteTopicById((int) $topic->id);

        return $this->success(['success' => true], 'Topic deleted');
    }
}
