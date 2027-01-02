<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Permission;
use App\Contracts\ForumIndexReaderInterface;
use App\Contracts\Repositories\ForumRepositoryInterface;
use App\Contracts\Repositories\PostRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UserClickTopic;
use App\Models\User;
use App\Repositories\TopicReadStateRepository;
use App\Repositories\TopicRepository;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Format;
use App\Support\Html;
use App\Support\Html\SafeHtml;
use App\Support\PageResponses;
use App\Support\Ratio;
use App\Support\RequestValues;
use App\Support\UserClass;
use App\Support\UserDisplay;
use App\Support\Validators;
use App\ViewModels\Forum\PostViewModel;
use App\ViewModels\Forum\ViewTopicViewModel;
use Illuminate\Http\Request;

/**
 * Builds the view-topic section (single topic with paginated posts
 * and mod toolbox) for the forums page.
 */
final class ForumTopicViewService
{
    public function __construct(
        private readonly ForumIndexReaderInterface $index,
        private readonly ForumRepositoryInterface $forumRepository,
        private readonly ?NexusCache $cache,
        private readonly TopicRepository $topicRepository,
        private readonly TopicReadStateRepository $readStateRepository,
        private readonly PostRepositoryInterface $postRepository,
        private readonly ForumAccessService $forumAccess,
    ) {}

    /**
     * Build the view-topic section.
     */
    public function buildViewTopic(ActorContext $actor, int $userId, Request $request, int $postsperpage): ViewTopicViewModel
    {
        $highlight = trim((string) ($request->query('highlight') ?? ''));
        $topicid = (int) ($request->query('topicid') ?? 0);
        PageResponses::assertId($topicid, true);
        $page = is_string($val = $request->query('page')) ? $val : 0;
        $authorid = (int) ($request->query('authorid') ?? 0);

        $topic = $this->topicRepository->getTopic($topicid);
        if (! $topic) {
            PageResponses::abort(__('forums.std_forum_error'), __('forums.std_topic_not_found'));
        }
        $arr = $topic->toArray();
        /** @var array{forumid: int|string, locked: bool|int|string, subject: string, sticky: int|string, views: int|string, ...} $arr */
        $forumid = (int) ($arr['forumid'] ?? 0);
        $locked = (bool) ($arr['locked'] ?? false);
        $orgsubject = (string) ($arr['subject'] ?? '');
        $subject = $highlight !== ''
            ? Format::highlight(e($highlight), e($orgsubject))
            : SafeHtml::fromPlainText($orgsubject);
        $sticky = ($arr['sticky'] ?? 0) == 1;
        $views = (int) ($arr['views'] ?? 0);

        $row = $this->index->getForumRow($forumid);
        /** @var array{name: string, minclassread: int|string, minclasswrite: int|string, ...} $row */
        $forumname = (string) ($row['name'] ?? '');
        $isForummod = $this->forumAccess->isModerator($forumid, 'forum');
        $isMod = Permission::can(PermissionEnum::POST_MANAGE) || $isForummod;

        if (UserDisplay::currentClass() < (int) ($row['minclassread'] ?? 0)) {
            PageResponses::abort(__('forums.std_error'), __('forums.std_unpermitted_viewing_topic'));
        }
        $maypost = ((UserDisplay::currentClass() >= (int) ($row['minclasswrite'] ?? 0) && ! $locked) || $isMod) && $actor->yes('forumpost');

        $this->topicRepository->incrementTopicViews($topicid);

        $postcount = $this->postRepository->countTopicPosts($topicid, $authorid ?: null);
        if (! $authorid) {
            $this->cache?->put('topic_'.$topicid.'_post_count', $postcount, 3600);
        }

        $perpage = $postsperpage;
        $pages = (int) ceil($postcount / max(1, $perpage));

        if ((isset($page[0])) && $page[0] == 'p') {
            $findpost = substr($page, 1);
            $postIds = $this->postRepository->getTopicPostIds($topicid, $authorid ?: null);
            $i = array_search($findpost, $postIds);
            if ($i === false) {
                $i = 0;
            }
            $page = (int) floor((int) $i / $perpage);
        }
        if ($page === 'last') {
            $page = $pages - 1;
        } elseif ($request->query->has('page')) {
            $page = (int) $page;
            if ($page < 0) {
                $page = 0;
            } elseif ($page > $pages - 1) {
                $page = $pages - 1;
            }
        } elseif ($actor->value('clicktopic', 1) == UserClickTopic::FIRSTPAGE->value) {
            $page = 0;
        } else {
            $page = $pages - 1;
        }
        $page = (int) $page;

        $offset = $page * $perpage;

        $postRows = $this->postRepository->getTopicPosts($topicid, $authorid ?: null, $offset, $perpage);
        $pc = $postRows->count();
        $allPosts = [];
        $uidArr = [];
        foreach ($postRows as $postObj) {
            $postArr = $postObj->toArray();
            $allPosts[] = $postArr;
            $uidArr[$postArr['userid'] ?? 0] = 1;
        }
        $uidArr = array_keys($uidArr);

        $neededColumns = ['id', 'class', 'enabled', 'privacy', 'avatar', 'signature', 'uploaded', 'downloaded', 'last_access', 'username', 'donor', 'leechwarn', 'warned', 'title'];
        $userInfoArr = $this->forumRepository->getUsersByIds($uidArr, $neededColumns);
        UserDisplay::preload(array_merge($uidArr, array_filter(array_map(fn ($p) => (int) ($p['editedby'] ?? 0), $allPosts))));

        $postCounts = [];
        $uncachedPosterIds = [];
        $cachedCounts = $uidArr === []
            ? []
            : ($this->cache?->getMany(array_map(fn ($id) => 'user_'.$id.'_post_count', $uidArr)) ?? []);
        foreach ($uidArr as $posterId) {
            $cached = $cachedCounts['user_'.$posterId.'_post_count'] ?? false;
            if ($cached !== false) {
                $postCounts[(int) $posterId] = Cast::toInt($cached);
            } else {
                $uncachedPosterIds[] = (int) $posterId;
            }
        }
        if ($uncachedPosterIds !== []) {
            $postCounts += $this->postRepository->countUserPostsBatch($uncachedPosterIds);
            foreach ($uncachedPosterIds as $posterId) {
                $this->cache?->put('user_'.$posterId.'_post_count', $postCounts[$posterId] ?? 0, 3600);
            }
        }
        $lpr = $this->index->getLastReadPostId($topicid, $actor);

        $renderedFmt = [];
        if ($this->cache !== null && $allPosts !== []) {
            $fmtKeys = array_map(static fn ($p) => 'fmt_post_'.md5((string) ($p['body'] ?? '')), $allPosts);
            if ($actor->yes('signatures')) {
                foreach ($allPosts as $p) {
                    /** @var array{userid: int|string, body: string, ...} $p */
                    $sigUser = $userInfoArr->get((int) ($p['userid'] ?? 0));
                    $sig = $sigUser instanceof User ? Cast::toStr($sigUser->signature ?? null) : '';
                    if ($sig !== '') {
                        $fmtKeys[] = 'fmt_sig2_'.md5($sig);
                    }
                }
            }
            $renderedFmt = $this->cache->getMany(array_values(array_unique($fmtKeys)));
        }
        $renderFmt = function (string $key, callable $render) use (&$renderedFmt): SafeHtml {
            $hit = $renderedFmt[$key] ?? false;
            if (is_string($hit)) {
                return SafeHtml::fromRenderedContent($hit);
            }
            /** @var SafeHtml $html */
            $html = $render();
            $this->cache?->put($key, (string) $html, 86400);
            $renderedFmt[$key] = (string) $html;

            return $html;
        };

        $posts = [];
        $pn = 0;
        foreach ($allPosts as $arr) {
            /** @var array{id: int|string, userid: int|string, body: string, editedby: int|string, editdate: string|null, added: string, ...} $arr */
            $pn++;
            $postid = (int) ($arr['id'] ?? 0);
            $posterid = (int) ($arr['userid'] ?? 0);

            $userInfo = $userInfoArr->get($posterid) ?: User::defaultUser();
            $arr2 = $userInfo->toArray();
            /** @var array{signature: string|null, avatar: string|null, class: int|string, uploaded: int|string|float, downloaded: int|string|float, last_access: string, username: string, ...} $arr2 */
            $forumposts = $postCounts[$posterid] ?? 0;

            $signature = $actor->yes('signatures') ? (string) ($arr2['signature'] ?? '') : '';
            $avatar = $actor->yes('avatars') ? (string) ($arr2['avatar'] ?? '') : '';
            if ($avatar === '') {
                $avatar = '/pic/default_avatar.png';
            }

            $isLast = $pn === $pc;
            if ($isLast && $postid > $lpr) {
                $this->readStateRepository->markPostRead($userId, $topicid, $postid, Cast::toInt($actor->value('last_catchup', 0)));
                $this->cache?->forget('user_'.$actor->id.'_last_read_post_list');
            }

            $bodyContent = $renderFmt('fmt_post_'.md5((string) ($arr['body'] ?? '')), static fn () => Format::formatComment((string) ($arr['body'] ?? '')));
            if ($highlight !== '') {
                $bodyContent = Format::highlight(htmlspecialchars($highlight), (string) $bodyContent);
            }

            $editedBy = null;
            $editedAtRaw = null;
            if (Validators::isId($arr['editedby'] ?? null)) {
                $editedBy = UserDisplay::username((int) ($arr['editedby'] ?? 0));
                $editedAtRaw = $arr['editdate'] ?? null;
            }

            $dt = date('Y-m-d H:i:s', (int) (defined('TIMENOW') ? constant('TIMENOW') : time()) - 900);
            $className = strip_tags((string) UserClass::name((int) ($arr2['class'] ?? 0), false, false, true));

            $posts[] = new PostViewModel(
                id: $postid,
                number: $pn + $offset,
                isLast: $isLast,
                anchorUrl: '/forums?action=viewtopic&topicid='.$topicid.'&page=p'.$postid.'#pid'.$postid,
                addedRaw: (string) ($arr['added'] ?? ''),
                by: UserDisplay::username($posterid, false, true, true, false, false, true),
                authorToggleUrl: $authorid
                    ? '/forums?action=viewtopic&topicid='.$topicid
                    : '/forums?action=viewtopic&topicid='.$topicid.'&authorid='.$posterid,
                authorToggleLabel: (string) ($authorid
                    ? __('forums.text_view_all_posts')
                    : __('forums.text_view_this_author_only')),
                avatarImage: UserDisplay::avatarImageWithContext(htmlspecialchars($avatar)),
                className: $className,
                postCount: (int) $forumposts,
                uploaded: Format::size(Cast::toFloat($arr2['uploaded'] ?? null)),
                downloaded: Format::size(Cast::toFloat($arr2['downloaded'] ?? null)),
                ratio: Ratio::forUserId($posterid),
                body: $bodyContent,
                signature: $signature !== ''
                    ? $renderFmt('fmt_sig2_'.md5($signature), static fn () => Format::formatComment($signature, true, false, false, true, 500, true, false, 1, 200))
                    : null,
                editedBy: $editedBy,
                editedAtRaw: $editedAtRaw,
                online: ($arr2['last_access'] ?? '') > $dt,
                posterId: $posterid,
                posterName: (string) ($arr2['username'] ?? ''),
                canQuote: $maypost,
                canDelete: $isMod,
                canEdit: ($actor->id == $posterid && ! $locked) || $isMod,
            );
        }

        $moveForums = [];
        if ($isMod) {
            foreach ($this->index->getForumRow(0) ?? [] as $forumRow) {
                /** @var array{id: int|string, minclasswrite: int|string, name: string} $forumRow */
                if ($forumRow['id'] != $forumid && UserDisplay::currentClass() >= (int) $forumRow['minclasswrite']) {
                    $moveForums[] = ['id' => (int) $forumRow['id'], 'name' => (string) $forumRow['name']];
                }
            }
        }

        return new ViewTopicViewModel(
            topicid: $topicid,
            forumid: $forumid,
            forumname: $forumname,
            sitename: SiteConfig::current()->basic->siteName(),
            subject: $subject,
            locked: $locked,
            sticky: $sticky,
            views: $views,
            mayPost: $maypost,
            isMod: $isMod,
            authorid: $authorid,
            requestUri: (string) RequestValues::serverValue('REQUEST_URI'),
            page: $page,
            pages: $pages,
            posts: $posts,
            moveForums: $moveForums,
            highlightColorOptions: $this->index->highlightColorOptions((string) (__('forums.select_color'))),
            quickReply: $maypost
                ? Html::quickReply('compose', 'body', (string) (__('forums.submit_add_reply')))
                : null,
            deniedNotice: ! $maypost
                ? view('components.forums.denied-notice', ['locked' => $locked])
                : null,
            keyScript: Html::keyShortcutScript($page, max(0, $pages - 1), Cast::toStr($request->attributes->get('csp_nonce', ''))),
        );
    }
}
