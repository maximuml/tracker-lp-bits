<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Permission;
use App\Contracts\ForumIndexServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Repositories\OverforumRepository;
use App\Repositories\TopicReadStateRepository;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\UserDisplay;
use App\ViewModels\Forum\ForumIndexViewModel;
use App\ViewModels\Forum\ForumRow;
use App\ViewModels\Forum\ForumStatsViewModel;
use App\ViewModels\Forum\LastPostRef;
use App\ViewModels\Forum\OverforumGroup;

/**
 * Builds the default forums index (overforums + forums list + stats)
 * and provides shared helpers used by the other forum page services.
 */
final class ForumIndexService implements ForumIndexServiceInterface
{
    /** @var array<int|string, mixed>|string|null Per-instance memo for getLastReadPostId(). */
    private array|string|null $lastReadPostList = null;

    public function __construct(
        private readonly ActorContext $actor,
        private readonly ForumCollaborators $data,
        private readonly OverforumRepository $overforumRepository,
        private readonly NexusCache $cache,
        private readonly TopicReadStateRepository $readStateRepository,
    ) {}

    /**
     * Build the default forums index (overforums + forums list + stats).
     */
    public function buildForumsIndex(ActorContext $actor, int $userId): ForumIndexViewModel
    {
        $Cache = $this->cache;
        $todayDate = date('Y-m-d');

        if ($actor->isAuthenticated()) {
            $this->data->forums->updateUserForumAccess($actor->id, date('Y-m-d H:i:s'));
        }

        $SITENAME = SiteConfig::current()->basic->siteName();
        $showforumstatsMain = SiteConfig::current()->main->showForumStats();

        $overforumsCached = $Cache->get('overforums_list');
        if (! is_array($overforumsCached) || $overforumsCached === []) {
            $overforums = $this->overforumRepository->getOverforumsList();
            $Cache->put('overforums_list', $overforums, 86400);
        } else {
            /** @var array<int, array<string, mixed>> $overforums */
            $overforums = $overforumsCached;
        }
        $forumRows = $this->getForumRow(0) ?? [];
        /** @var list<array<string, mixed>> $forums */
        $forums = [];
        foreach ($forumRows as $forumRow) {
            if (is_array($forumRow)) {
                /** @var array<string, mixed> $forumRow */
                $forums[] = $forumRow;
            }
        }
        $overforumIds = array_map(static fn (array $a): int => Cast::toInt($a['id'] ?? null), $overforums);
        $readable = static fn (array $f): bool => UserDisplay::currentClass() >= Cast::toInt($f['minclassread'] ?? null);
        $currentClass = UserDisplay::currentClass();

        $visibleForums = [];
        foreach ($forums as $f) {
            if ($readable($f)) {
                $visibleForums[] = $f;
            }
        }

        $prefetchKeys = [];
        foreach ($visibleForums as $f) {
            $fid = Cast::toInt($f['id'] ?? null);
            $prefetchKeys[] = 'forum_'.$fid.'_last_replied_topic_content';
            $prefetchKeys[] = 'forum_'.$fid.'_post_'.$todayDate.'_count';
        }
        $prefetched = $prefetchKeys === [] ? [] : $Cache->getMany($prefetchKeys);

        // Resolve per-forum data in batched passes — lazy per-forum
        // fallbacks used to cost ~3 queries per forum on a cold cache.
        /** @var array<int, array<array-key, mixed>|false> $repliedByForum */
        $repliedByForum = [];
        $todayCounts = [];
        $missingReplied = [];
        $missingCounts = [];
        foreach ($visibleForums as $f) {
            $fid = Cast::toInt($f['id'] ?? null);
            $arr = $prefetched['forum_'.$fid.'_last_replied_topic_content'] ?? false;
            if (is_array($arr) && $arr !== []) {
                $repliedByForum[$fid] = $arr;
            } else {
                $missingReplied[] = $fid;
            }
            $count = $prefetched['forum_'.$fid.'_post_'.$todayDate.'_count'] ?? false;
            if (is_numeric($count)) {
                $todayCounts[$fid] = (int) $count;
            } else {
                $missingCounts[] = $fid;
            }
        }
        if ($missingReplied !== []) {
            $batched = $this->data->topics->getLastTopicsByForums($missingReplied);
            foreach ($missingReplied as $fid) {
                $arr = isset($batched[$fid]) ? $batched[$fid]->toArray() : false;
                $repliedByForum[$fid] = $arr;
                $Cache->put('forum_'.$fid.'_last_replied_topic_content', $arr, 900);
            }
        }
        $postIds = [];
        foreach ($repliedByForum as $arr) {
            if (is_array($arr) && ! empty($arr['lastpost'])) {
                $postIds[] = is_numeric($arr['lastpost']) ? (int) $arr['lastpost'] : 0;
            }
        }
        $postIds = array_values(array_unique($postIds));
        $postRows = $postIds === [] ? [] : $Cache->getMany(array_map(static fn (int $id): string => 'post_'.$id.'_content', $postIds));
        $missingPostIds = [];
        foreach ($postIds as $id) {
            if (($postRows['post_'.$id.'_content'] ?? false) === false) {
                $missingPostIds[] = $id;
            }
        }
        if ($missingPostIds !== []) {
            $fetched = $this->data->posts->findPostArraysByIds($missingPostIds);
            foreach ($missingPostIds as $id) {
                $row = $fetched[$id] ?? null;
                $postRows['post_'.$id.'_content'] = $row;
                $Cache->put('post_'.$id.'_content', $row, 7200);
            }
        }
        if ($missingCounts !== []) {
            foreach ($this->data->posts->getForumTodayPostCounts($missingCounts, $todayDate) as $fid => $cnt) {
                $todayCounts[$fid] = $cnt;
            }
            foreach ($missingCounts as $fid) {
                $cnt = $todayCounts[$fid] ?? 0;
                $todayCounts[$fid] = $cnt;
                $Cache->put('forum_'.$fid.'_post_'.$todayDate.'_count', $cnt, 1800);
            }
        }

        $posterIds = [];
        foreach ($postRows as $row) {
            if (is_array($row)) {
                $posterIds[] = Cast::toInt($row['userid'] ?? null);
            }
        }
        UserDisplay::preload($posterIds);

        $sections = [];
        foreach ($overforums as $a) {
            if ($currentClass < Cast::toInt($a['minclassview'] ?? null)) {
                continue;
            }
            $forid = Cast::toInt($a['id'] ?? null);
            $rows = [];
            foreach ($visibleForums as $f) {
                if (Cast::toInt($f['forid'] ?? null) === $forid) {
                    $rows[] = $this->forumRow($f, $actor, $repliedByForum, $postRows, $todayCounts);
                }
            }
            $sections[] = new OverforumGroup(Cast::toStr($a['name'] ?? null), $rows);
        }

        $orphans = [];
        foreach ($visibleForums as $f) {
            if (! in_array(Cast::toInt($f['forid'] ?? null), $overforumIds, true)) {
                $orphans[] = $this->forumRow($f, $actor, $repliedByForum, $postRows, $todayCounts);
            }
        }
        if ($orphans !== []) {
            $sections[] = new OverforumGroup((string) __('forums.col_forums'), $orphans);
        }

        return new ForumIndexViewModel(
            siteName: $SITENAME,
            canManageForums: Permission::can(PermissionEnum::FORUM_MANAGE),
            sections: $sections,
            stats: $showforumstatsMain ? $this->loadStats($todayDate) : null,
        );
    }

    /**
     * Build one forum row (name, counts, last post, moderators).
     *
     * @param  array<string, mixed>  $forums_arr
     * @param  array<int, array<array-key, mixed>|false>  $repliedByForum
     * @param  array<string, mixed>  $postRows  resolved post_*_content rows
     * @param  array<int, int>  $todayCounts  resolved forum_* post counts
     */
    private function forumRow(array $forums_arr, ActorContext $actor, array $repliedByForum, array $postRows, array $todayCounts): ForumRow
    {
        $forumid = Cast::toInt($forums_arr['id'] ?? null);

        $forummoderatorsHtml = $this->data->lookup->moderatorsHtml($forumid);

        $arr = $repliedByForum[$forumid] ?? false;

        $lastPost = null;
        $hasUnread = false;
        if ($arr) {
            $lastpostid = Cast::toInt($arr['lastpost'] ?? null);
            $post_arr = $postRows['post_'.$lastpostid.'_content'] ?? null;
            if (! is_array($post_arr)) {
                $post_arr = [];
            }
            $lasttopicid = Cast::toInt($arr['id'] ?? null);
            $fullSubject = Cast::toStr($arr['subject'] ?? null);
            $displaySubject = $fullSubject;
            if (mb_strlen($displaySubject, 'UTF-8') > 35) {
                $displaySubject = mb_substr($displaySubject, 0, 33, 'UTF-8').'..';
            }
            $lastPost = new LastPostRef(
                topicId: $lasttopicid,
                subject: $displaySubject,
                fullSubject: $fullSubject,
                hlcolor: Cast::toInt($arr['hlcolor'] ?? null),
                date: Cast::toStr($post_arr['added'] ?? null),
                poster: UserDisplay::username(Cast::toInt($post_arr['userid'] ?? null)),
            );
            $hasUnread = $this->getLastReadPostId($lasttopicid, $actor) < $lastpostid;
        }

        $posttodaycount = $todayCounts[$forumid] ?? 0;

        return new ForumRow(
            id: $forumid,
            name: Cast::toStr($forums_arr['name'] ?? null),
            description: Cast::toStr($forums_arr['description'] ?? null),
            topicCount: Cast::toInt($forums_arr['topiccount'] ?? null),
            postCount: Cast::toInt($forums_arr['postcount'] ?? null),
            postsToday: (int) $posttodaycount,
            hasUnread: $hasUnread,
            lastPost: $lastPost,
            moderators: $forummoderatorsHtml,
        );
    }

    /**
     * Load the forum stats counters.
     */
    private function loadStats(string $todayDate): ForumStatsViewModel
    {
        $Cache = $this->cache;

        if (! $activeforumuser_num = $Cache->get('active_forum_user_count')) {
            $activeforumuser_num = $this->data->forums->getActiveForumUserCount();
            $Cache->put('active_forum_user_count', $activeforumuser_num, 300);
        }
        if (! $postcount = $Cache->get('total_posts_count')) {
            $postcount = $this->data->posts->getTotalPostsCount();
            $Cache->put('total_posts_count', $postcount, 96400);
        }
        if (! $topiccount = $Cache->get('total_topics_count')) {
            $topiccount = $this->data->topics->getTotalTopicsCount();
            $Cache->put('total_topics_count', $topiccount, 96500);
        }
        if (! $todaypostcount = $Cache->get('today_'.$todayDate.'_posts_count')) {
            $todaypostcount = $this->data->posts->getTodayPostsCount($todayDate);
            $Cache->put('today_'.$todayDate.'_posts_count', $todaypostcount, 700);
        }

        return new ForumStatsViewModel(
            posts: Cast::toInt($postcount),
            topics: Cast::toInt($topiccount),
            todayPosts: Cast::toInt($todaypostcount),
            activeUsers: Cast::toInt($activeforumuser_num),
        );
    }

    /**
     * Mark all topics as read for the current user.
     */
    public function catchUp(): void
    {
        if ($this->actor->isGuest()) {
            return;
        }

        $CURUSER = $this->actor->toLegacyArray();
        $Cache = $this->cache;
        $curUserId = Cast::toInt($CURUSER['id'] ?? null);
        $this->readStateRepository->clearReadPosts($curUserId);
        $Cache->forget('user_'.$curUserId.'_last_read_post_list');
        $lastpostid = $this->data->posts->getLastPostId();
        if ($lastpostid) {
            $CURUSER['last_catchup'] = $lastpostid;
            $this->data->posts->updateLastCatchup($curUserId, $lastpostid);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getForumRow(int $forumid = 0): ?array
    {
        $Cache = $this->cache;
        $forumsCached = $Cache->get('forums_list');
        if (! is_array($forumsCached) || $forumsCached === []) {
            $forums = $this->data->forums->getForumsList();
            $Cache->put('forums_list', $forums, 86400);
        } else {
            /** @var array<int, array<string, mixed>> $forums */
            $forums = $forumsCached;
        }
        if (! $forumid) {
            /** @var array<string, mixed> $forumsList */
            $forumsList = $forums;

            return $forumsList;
        }

        return $forums[$forumid] ?? null;
    }

    public function getLastReadPostId(int $topicid, ActorContext $actor): int
    {
        $Cache = $this->cache;
        $ret = $this->lastReadPostList;
        if (! $ret) {
            $cached = $Cache->get('user_'.$actor->id.'_last_read_post_list');
            if (! $cached) {
                $ret = $this->readStateRepository->getLastReadPosts($actor->id);
                $Cache->put('user_'.$actor->id.'_last_read_post_list', $ret !== null ? $ret : 'no record', 900);
            } else {
                $ret = is_array($cached) || is_string($cached) ? $cached : null;
            }
        }
        $this->lastReadPostList = $ret;
        $lastCatchup = Cast::toInt($actor->value('last_catchup', 0));
        if (is_array($ret) && (isset($ret[$topicid])) && $lastCatchup < Cast::toInt($ret[$topicid])) {
            return Cast::toInt($ret[$topicid]);
        } elseif ($lastCatchup) {
            return $lastCatchup;
        }

        return 0;
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    public function highlightColorOptions(string $selectColorLabel): array
    {
        $colors = [
            1 => 'Black', 2 => 'Sienna', 3 => 'Dark Olive Green', 4 => 'Dark Green',
            5 => 'Dark Slate Blue', 6 => 'Navy', 7 => 'Indigo', 8 => 'Dark Slate Gray',
            9 => 'Dark Red', 10 => 'Dark Orange', 11 => 'Olive', 12 => 'Green',
            13 => 'Teal', 14 => 'Blue', 15 => 'Slate Gray', 16 => 'Dim Gray',
            17 => 'Red', 18 => 'Sandy Brown', 19 => 'Yellow Green', 20 => 'Sea Green',
            21 => 'Medium Turquoise', 22 => 'Royal Blue', 23 => 'Purple', 24 => 'Gray',
            25 => 'Magenta', 26 => 'Orange', 27 => 'Yellow', 28 => 'Lime',
            29 => 'Cyan', 30 => 'Deep Sky Blue', 31 => 'Dark Orchid', 32 => 'Silver',
            33 => 'Pink', 34 => 'Wheat', 35 => 'Lemon Chiffon', 36 => 'Pale Green',
            37 => 'Pale Turquoise', 38 => 'Light Blue', 39 => 'Plum', 40 => 'White',
        ];
        $options = [['value' => 0, 'label' => $selectColorLabel]];
        foreach ($colors as $value => $name) {
            $options[] = ['value' => $value, 'label' => $name];
        }

        return $options;
    }
}
