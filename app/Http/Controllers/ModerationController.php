<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\OfferRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\ReportType;
use App\Http\Requests\ReportRequest;
use App\Models\Comment;
use App\Repositories\CommentRepository;
use App\Repositories\ModerationRepository;
use App\Services\PermissionChecker;
use App\Support\Cache\NexusCache;
use App\Support\Html\SafeHtml;
use App\Support\Pagination;
use App\Support\Time;
use App\Support\UserClass;
use App\Support\UserDisplay;
use App\Support\Validators;
use App\ViewModels\ReportsPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class ModerationController extends BasePageController
{
    public function __construct(private readonly PermissionChecker $permissionChecker, private readonly OfferRepositoryInterface $offerRepository, private readonly CommentRepository $commentRepository, private readonly TorrentRepositoryInterface $torrentRepository, private readonly UserRepositoryInterface $userRepository,
        private readonly ActorContext $actor,
        private readonly ?NexusCache $cache,
        private readonly ModerationRepository $moderationRepository,
    ) {}

    public function reportSubmit(ReportRequest $request): View|RedirectResponse|Response
    {
        return $this->report($request);
    }

    public function report(Request $request): View|RedirectResponse|Response
    {
        $actor = $this->actor->toLegacyArray();
        $currentUserId = (int) ($this->actor->id);
        $staffmemClass = defined('UC_STAFFMEM') ? \constant('UC_STAFFMEM') : (defined('UC_MODERATOR') ? \constant('UC_MODERATOR') : 0);

        $cache = $this->cache;

        $reportofferid = (int) ($request->query('reportofferid') ?? 0);
        $user = (int) ($request->query('user') ?? 0);
        $commentid = (int) ($request->query('commentid') ?? 0);
        $torrent = (int) ($request->query('torrent') ?? 0);
        $forumpost = (int) ($request->query('forumpost') ?? 0);

        $takeuser = (int) ($request->post('takeuser') ?? 0);
        $takecommentid = (int) ($request->post('takecommentid') ?? 0);
        $taketorrent = (int) ($request->post('taketorrent') ?? 0);
        $takeforumpost = (int) ($request->post('takeforumpost') ?? 0);
        $takereportofferid = (int) ($request->post('takereportofferid') ?? 0);
        $takereason = trim((string) $request->post('reason'));

        $repo = $this->moderationRepository;
        $doTakeReport = function (int $reportid, string $type, string $reason) use ($currentUserId, $cache, $repo): Response|RedirectResponse {
            // UX-audit-3 №9: a missing reason is an input-validation failure —
            // the full-page abort destroyed the report's context (which user,
            // torrent or post was being reported). Redirect back with the
            // error flashed so the chrome shows it in place.
            if (! Validators::isId($reportid) || $reason === '') {
                return redirect()->back()->withErrors(['reason' => __('report.std_missing_reason')])->withInput();
            }

            if ($repo->reportExists($currentUserId, $reportid, $type)) {
                return $this->abortResponse(__('report.std_error'), __('report.std_already_reported_this'), true, 400);
            }

            if (! $repo->createReport([
                'addedby' => $currentUserId,
                'reportid' => $reportid,
                'type' => $type,
                'reason' => $reason,
                'added' => date('Y-m-d H:i:s'),
            ])) {
                return $this->abortResponse(__('report.std_error'), __('report.std_already_reported_this'), true, 400);
            }

            $cache?->forget('staff_report_count');
            $cache?->forget('staff_new_report_count');

            return $this->abortResponse(__('report.std_message'), __('report.std_successfully_reported'), false, 200);
        };

        if ($takereportofferid && Validators::isId($takereportofferid)) {
            return $doTakeReport($takereportofferid, 'offer', $takereason);
        }
        if ($takeuser && Validators::isId($takeuser)) {
            return $doTakeReport($takeuser, 'user', $takereason);
        }
        if ($taketorrent && Validators::isId($taketorrent)) {
            return $doTakeReport($taketorrent, 'torrent', $takereason);
        }
        if ($takeforumpost && Validators::isId($takeforumpost)) {
            return $doTakeReport($takeforumpost, 'post', $takereason);
        }
        if ($takecommentid && Validators::isId($takecommentid)) {
            return $doTakeReport($takecommentid, 'comment', $takereason);
        }

        if ($user && Validators::isId($user)) {
            if ($user == $currentUserId) {
                return $this->abortResponse(__('report.std_sorry'), __('report.std_cannot_report_oneself'), true, 403);
            }
            $userRow = $this->userRepository->findById((int) $user, ['username', 'class']);
            if (! $userRow) {
                return $this->abortResponse(__('report.std_error'), __('report.std_invalid_user_id'), true, 404);
            }
            $userClassId = (int) ($userRow->class ?? 0);
            if ($userClassId >= $staffmemClass) {
                $msg = (__('report.std_cannot_report')).UserClass::name($userClassId, false, true, true);

                return $this->abortResponse(__('report.std_sorry'), $msg, true, 403);
            }

            $form = view('components.moderation.confirm', [
                'pre' => (string) __('report.text_are_you_sure_user'),
                'kind' => 'user',
                'userHtml' => UserDisplay::username($user),
                'mid' => (string) __('report.text_to_staff'),
                'extraNote' => (string) __('report.text_not_for_leechers'),
                'field' => 'takeuser',
                'id' => $user,
            ])->render();

            return $this->abortResponse(__('report.std_are_you_sure'), $form, false, 200);
        }

        if ($torrent && Validators::isId($torrent)) {
            $name = $this->torrentRepository->getNameById((int) $torrent);
            if (! $name) {
                return $this->abortResponse(__('report.std_error'), __('report.std_invalid_torrent_id'), true, 404);
            }
            $form = view('components.moderation.confirm', [
                'pre' => (string) __('report.text_are_you_sure_torrent'),
                'kind' => 'torrent',
                'id' => $torrent,
                'name' => (string) $name,
                'mid' => (string) __('report.text_to_staff'),
                'extraNote' => null,
                'field' => 'taketorrent',
            ])->render();

            return $this->abortResponse(__('report.std_are_you_sure'), $form, false, 200);
        }

        if ($forumpost && Validators::isId($forumpost)) {
            $arr = $this->moderationRepository->getForumPost($forumpost);
            if ($arr === null) {
                return $this->abortResponse(__('report.std_error'), __('report.std_invalid_post_id'), true, 404);
            }
            $form = view('components.moderation.confirm', [
                'pre' => (string) __('report.text_are_you_sure_post'),
                'kind' => 'post',
                'id' => $forumpost,
                'topicid' => $arr['topicid'],
                'subject' => (string) $arr['subject'],
                'userHtml' => UserDisplay::username($arr['postuserid']),
                'mid' => (string) __('report.text_to_staff'),
                'extraNote' => null,
                'field' => 'takeforumpost',
            ])->render();

            return $this->abortResponse(__('report.std_are_you_sure'), $form, false, 200);
        }

        if ($commentid && Validators::isId($commentid)) {
            $comment = $this->commentRepository->findById((int) $commentid, ['id', 'user', 'torrent', 'offer', 'anonymous']);
            if (! $comment) {
                return $this->abortResponse(__('report.std_error'), __('report.std_invalid_comment_id'), true, 404);
            }
            if ($comment->torrent ?? null) {
                $name = $this->torrentRepository->getNameById((int) $comment->torrent);
                $url = '/web/details/'.$comment->torrent.'#'.$commentid;
                $of = __('report.text_of_torrent');
            } elseif ($comment->offer ?? null) {
                $name = $this->offerRepository->getOfferName((int) $comment->offer);
                $url = '/web/offers?id='.$comment->offer.'&off_details=1#'.$commentid;
                $of = __('report.text_of_offer');
            } else {
                return $this->abortResponse(__('report.std_error'), __('report.std_orphaned_comment'), true, 404);
            }
            $form = view('components.moderation.confirm', [
                'pre' => (string) __('report.text_are_you_sure_comment'),
                'kind' => 'comment',
                'id' => $commentid,
                'of' => (string) $of,
                'url' => $url,
                'name' => (string) $name,
                'userHtml' => $this->commentAuthorHtml($comment, $currentUserId),
                'mid' => (string) __('report.text_to_staff'),
                'extraNote' => null,
                'field' => 'takecommentid',
            ])->render();

            return $this->abortResponse(__('report.std_are_you_sure'), $form, false, 200);
        }

        if ($reportofferid && Validators::isId($reportofferid)) {
            $offer = $this->offerRepository->findOffer((int) $reportofferid, ['id', 'name']);
            if (! $offer) {
                return $this->abortResponse(__('report.std_error'), __('report.std_invalid_offer_id'), true, 404);
            }
            $form = view('components.moderation.confirm', [
                'pre' => (string) __('report.text_are_you_sure_offer'),
                'kind' => 'offer',
                'id' => $offer->id ?? 0,
                'name' => (string) ($offer->name ?? ''),
                'mid' => (string) __('report.text_to_staff'),
                'extraNote' => null,
                'field' => 'takereportofferid',
            ])->render();

            return $this->abortResponse(__('report.std_are_you_sure'), $form, false, 200);
        }

        return $this->abortResponse(__('report.std_error'), __('report.std_invalid_action'), true, 400);

    }

    public function reports(Request $request): View|RedirectResponse|Response
    {
        $actor = $this->actor->toLegacyArray();
        $currentUserId = (int) ($this->actor->id);

        if (! $this->permissionChecker->userCan(PermissionEnum::STAFF_MEMBER->value, false, $currentUserId)) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $repo = $this->moderationRepository;
        $count = $repo->countReports();
        if (! $count) {
            return $this->abortResponse(__('reports.std_oho'), __('reports.std_no_report'), true, 404);
        }

        $perpage = 10;
        [$pagertop, $pagerbottom, , $offset, $rpp, , $pager] = Pagination::pager($perpage, $count, '/web/reports?');

        $reportRows = $repo->getReports($offset, $rpp);

        $rows = [];
        foreach ($reportRows as $reportRow) {
            $row = (array) $reportRow;

            $row['dealtwith'] = (bool) $row['dealtwith'];
            if ($row['dealtwith']) {
                $row['dealtbyHtml'] = UserDisplay::username($row['dealtby']);
            }

            $type = '';
            $reporting = '';
            $typeEnum = is_numeric($row['type']) ? ReportType::tryFrom((int) $row['type']) : null;
            $typeString = $typeEnum?->stringValue() ?? (string) $row['type'];
            switch ($typeString) {
                case 'torrent':
                    $type = __('reports.text_torrent');
                    $torrent = $this->torrentRepository->findById((int) $row['reportid'], ['id', 'name']);
                    if (! $torrent) {
                        $reporting = (string) (__('reports.text_torrent_does_not_exist'));
                    } else {
                        $reporting = view('components.moderation.reporting_cell', [
                            'kind' => 'torrent',
                            'id' => $torrent->id ?? 0,
                            'name' => (string) ($torrent->name ?? ''),
                        ]);
                    }
                    break;
                case 'user':
                    $type = __('reports.text_user');
                    $userId = $this->userRepository->existsById((int) $row['reportid']) ? (int) $row['reportid'] : null;
                    if (! $userId) {
                        $reporting = (string) (__('reports.text_user_does_not_exist'));
                    } else {
                        $reporting = view('components.moderation.reporting_cell', [
                            'kind' => 'user',
                            'userHtml' => UserDisplay::username($userId),
                        ]);
                    }
                    break;
                case 'offer':
                    $type = __('reports.text_offer');
                    $offer = $this->offerRepository->findOffer((int) $row['reportid'], ['id', 'name']);
                    if (! $offer) {
                        $reporting = (string) (__('reports.text_offer_does_not_exist'));
                    } else {
                        $reporting = view('components.moderation.reporting_cell', [
                            'kind' => 'offer',
                            'id' => $offer->id ?? 0,
                            'name' => (string) ($offer->name ?? ''),
                        ]);
                    }
                    break;
                case 'post':
                    $type = __('reports.text_forum_post');
                    $arr = $this->moderationRepository->getForumPost((int) $row['reportid']);
                    if ($arr === null) {
                        $reporting = (string) (__('reports.text_post_does_not_exist'));
                    } else {
                        $reporting = view('components.moderation.reporting_cell', [
                            'kind' => 'post',
                            'id' => $row['reportid'],
                            'topicid' => $arr['topicid'],
                            'subject' => (string) $arr['subject'],
                            'userHtml' => UserDisplay::username($arr['postuserid']),
                        ]);
                    }
                    break;
                case 'comment':
                    $type = __('reports.text_comment');
                    $comment = $this->commentRepository->findById((int) $row['reportid'], ['id', 'user', 'torrent', 'offer', 'anonymous']);
                    if (! $comment) {
                        $reporting = (string) (__('reports.text_comment_does_not_exist'));
                    } else {
                        if ($comment->torrent ?? null) {
                            $name = $this->torrentRepository->getNameById((int) $comment->torrent);
                            $url = '/web/details/'.$comment->torrent.'#cid'.$row['reportid'];
                            $of = __('reports.text_of_torrent');
                        } elseif ($comment->offer ?? null) {
                            $name = $this->offerRepository->getOfferName((int) $comment->offer);
                            $url = '/web/offers?id='.$comment->offer.'&off_details=1#cid'.$row['reportid'];
                            $of = __('reports.text_of_offer');
                        } else {
                            $name = '';
                            $url = '';
                            $of = 'unknown';
                        }
                        $reporting = view('components.moderation.reporting_cell', [
                            'kind' => 'comment',
                            'id' => $row['reportid'],
                            'of' => (string) $of,
                            'url' => $url,
                            'name' => (string) $name,
                            'userHtml' => $this->commentAuthorHtml($comment, $currentUserId),
                        ]);
                    }
                    break;
            }

            $row['type_label'] = $type;
            $row['reporting'] = $reporting;
            $row['added_formatted'] = Time::formatHtml($row['added']);
            $row['reporterHtml'] = UserDisplay::username($row['addedby']);
            $rows[] = $row;
        }

        return $this->renderPage($request, 'reports', true, [
            'vm' => new ReportsPageViewModel(
                rows: $rows,
                pager: $pager,
            ),
        ]);

    }

    private function commentAuthorHtml(Comment $comment, int $currentUserId): SafeHtml
    {
        if ($comment->anonymous
            && (int) $comment->user !== $currentUserId
            && ! $this->permissionChecker->userCan(PermissionEnum::VIEW_ANONYMOUS->value, false, $currentUserId)) {
            return SafeHtml::fromPlainText((string) __('details.text_anonymous'));
        }

        return UserDisplay::username((int) ($comment->user ?? 0));
    }
}
