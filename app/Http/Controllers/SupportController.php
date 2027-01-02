<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\Repositories\ComplainRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Http\Requests\ComplainNewRequest;
use App\Http\Requests\ComplainReplyRequest;
use App\Http\Requests\ComplainToggleRequest;
use App\Models\Setting;
use App\Services\ComplainService;
use App\Support\Captcha;
use App\Support\Cast;
use App\Support\Html;
use App\Support\Network;
use App\Support\Pagination;
use App\Support\UserDisplay;
use App\ViewModels\ComplainsPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class SupportController extends BasePageController
{
    public function __construct(
        private readonly ComplainRepositoryInterface $complainRepository,
        private readonly ComplainService $complainService,
        private readonly ActorContext $actor,
        private readonly UserRepositoryInterface $userRepository,
    ) {}

    public function complains(Request $request): View|RedirectResponse|Response
    {
        $currentUser = (array) ($this->actor->toLegacyArray());
        $uid = (int) ($this->actor->id);
        $isAdmin = Permission::can(PermissionEnum::STAFF_MEMBER);

        if ($uid > 0 && ! $isAdmin) {
            return $this->abortResponse(('Error'), 'Permission denied.');
        }
        if (! $isAdmin && ! Setting::getIsComplainEnabled()) {
            return $this->abortResponse(__('functions.std_error'), __('complains.complain_not_enabled'));
        }

        $action = filter_var(Cast::toStr($request->input('action') ?? ''), FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if (empty($action) && $isAdmin) {
            $action = 'list';
        }

        return match ($action) {
            'list' => $this->complainList($request, $isAdmin),
            'view' => $this->complainView($request, $uid, $isAdmin),
            default => $this->complainCompose($request, $uid),
        };
    }

    public function complainNewPost(ComplainNewRequest $request): RedirectResponse|Response
    {
        if (($abort = $this->complainsGate()) !== null) {
            return $abort;
        }

        return $this->complainNew($request);
    }

    public function complainReplyPost(ComplainReplyRequest $request): RedirectResponse|Response
    {
        if (($abort = $this->complainsGate()) !== null) {
            return $abort;
        }

        return $this->complainReply($request, $this->complainsUid());
    }

    public function complainAnsweredPost(ComplainToggleRequest $request): RedirectResponse|Response
    {
        if (($abort = $this->complainsGate()) !== null) {
            return $abort;
        }

        return $this->complainToggle($request, Permission::can(PermissionEnum::STAFF_MEMBER), 'answered');
    }

    public function complainUnansweredPost(ComplainToggleRequest $request): RedirectResponse|Response
    {
        if (($abort = $this->complainsGate()) !== null) {
            return $abort;
        }

        return $this->complainToggle($request, Permission::can(PermissionEnum::STAFF_MEMBER), 'unanswered');
    }

    private function complainsUid(): int
    {
        $currentUser = (array) ($this->actor->toLegacyArray());

        return (int) ($this->actor->id);
    }

    private function complainsGate(): ?Response
    {
        $uid = $this->complainsUid();
        $isAdmin = Permission::can(PermissionEnum::STAFF_MEMBER);

        if ($uid > 0 && ! $isAdmin) {
            return $this->abortResponse(('Error'), 'Permission denied.');
        }
        if (! $isAdmin && ! Setting::getIsComplainEnabled()) {
            return $this->abortResponse(__('functions.std_error'), __('complains.complain_not_enabled'));
        }

        return null;
    }

    private function complainNew(Request $request): RedirectResponse|Response
    {
        if (! Captcha::checkCode(
            Cast::toStr($request->input('imagehash') ?? ''),
            Cast::toStr($request->input('imagestring') ?? ''),
            '/web/complains',
            false,
            true,
        )) {
            return $this->abortResponse(__('functions.std_error'), __('complains.text_new_failure'));
        }

        $email = Cast::toStr(filter_var(Cast::toStr($request->input('email') ?? ''), FILTER_VALIDATE_EMAIL));
        $body = Cast::toStr(filter_var(Cast::toStr($request->input('body') ?? ''), FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        if (empty($email) || empty($body)) {
            return $this->abortResponse(__('functions.std_error'), __('complains.text_new_failure'));
        }

        $uuid = $this->complainService->createComplain($email, $body, Network::clientIp());
        if ($uuid === null) {
            return $this->abortResponse(__('functions.std_error'), __('complains.text_new_failure'));
        }

        return redirect('/web/complains?action=view&id='.urlencode($uuid));
    }

    private function complainReply(Request $request, int $uid): RedirectResponse|Response
    {
        $id = Cast::toInt($request->input('id', 0));
        $body = Cast::toStr(filter_var(Cast::toStr($request->input('body') ?? ''), FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        if ($id <= 0 || empty($body)) {
            return $this->abortResponse(__('functions.std_error'), __('complains.text_new_failure'));
        }

        if ($uid <= 0) {
            $uuid = Cast::toStr(filter_var(Cast::toStr($request->input('uuid') ?? ''), FILTER_SANITIZE_FULL_SPECIAL_CHARS));
            $owns = $this->complainRepository->existsByIdAndUuid($id, $uuid);
            if (! $owns) {
                return $this->abortResponse(('Error'), 'Permission denied.');
            }
        }

        $ok = $this->complainService->replyToComplain($id, $uid, $body, Network::clientIp());
        if (! $ok) {
            return $this->abortResponse(__('functions.std_error'), 'Complain not found.');
        }

        return redirect()->to($this->sameHostReferer($request));
    }

    private function complainToggle(Request $request, bool $isAdmin, string $action): RedirectResponse|Response
    {
        if (! $isAdmin) {
            return $this->abortResponse(('Error'), 'Permission denied.');
        }

        $id = Cast::toInt($request->input('id', 0));
        if ($id <= 0) {
            return $this->abortResponse(('Error'), 'Permission denied.');
        }

        $this->complainService->toggleAnswered($id, $action === 'answered');

        return redirect()->to($this->sameHostReferer($request));
    }

    /**
     * The referer round-trip is only followed when it stays on this
     * host — an attacker-controlled Referer must not turn these POST
     * endpoints into open redirects.
     */
    private function sameHostReferer(Request $request): string
    {
        $referer = Cast::toStr($request->headers->get('referer', ''));
        // Root-relative targets are always safe; protocol-relative ones
        // (//evil.example) parse with a host and fall through to the
        // same-host comparison below.
        if (str_starts_with($referer, '/') && ! str_starts_with($referer, '//')) {
            return $referer;
        }
        $host = parse_url($referer, PHP_URL_HOST);
        if ($host !== null && strcasecmp((string) $host, (string) $request->getHost()) === 0) {
            return $referer;
        }

        return '/web/complains';
    }

    private function complainList(Request $request, bool $isAdmin): View|RedirectResponse|Response
    {
        if (! $isAdmin) {
            return $this->abortResponse(('Error'), 'Permission denied.');
        }

        $pendingRows = [];
        if ($request->input('page') === null) {
            $pendingRows = $this->complainRepository->listPending();
        }

        $count = $this->complainRepository->countAnswered();
        [$pagertop, $pagerbottom, , $offset, $rpp, , $pager] = Pagination::pager(20, $count, '?action=list&');
        $processedRows = $this->complainRepository->listAnswered($offset, $rpp);

        return $this->renderPage($request, 'complains', false, [
            'vm' => ComplainsPageViewModel::fromPageData([
                'mode' => 'list',
                'pendingRows' => $pendingRows,
                'processedRows' => $processedRows,
                'count' => $count,
                'pagertop' => $pagertop,
                'pagerbottom' => $pagerbottom,
                'pager' => $pager,
                'page' => $request->input('page'),
                'title' => __('complains.text_complain'),
                'isAdmin' => $isAdmin,
                'isLogin' => true,
            ])]);
    }

    private function complainView(Request $request, int $uid, bool $isAdmin): View|RedirectResponse|Response
    {
        $uuid = Cast::toStr(filter_var(Cast::toStr($request->input('id') ?? ''), FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        if (strlen($uuid) !== 36) {
            return $this->abortResponse(('Error'), 'Permission denied.');
        }

        $complain = $this->complainRepository->findByUuid($uuid) ?? [];
        if (empty($complain)) {
            return $this->abortResponse(('Error'), 'Complain not found.');
        }

        $user = $this->userRepository->findByEmail(Cast::toStr($complain['email'] ?? null), ['id', 'username']);

        $replyRows = $this->complainRepository->listReplies(Cast::toInt($complain['id'] ?? null));

        $replyUserIds = array_filter(array_unique(array_map(static fn ($v): string => Cast::toStr($v), array_column($replyRows, 'userid'))));
        $replyUserMap = [];
        foreach ($replyUserIds as $rUid) {
            $replyUserMap[Cast::toInt($rUid)] = UserDisplay::plainUsername(Cast::toInt($rUid));
        }

        $replyBoxHtml = Html::quickReply('reply', 'body', __('complains.text_reply'));

        return $this->renderPage($request, 'complains', false, [
            'vm' => ComplainsPageViewModel::fromPageData([
                'mode' => 'view',
                'complain' => $complain,
                'user' => $user?->toArray(),
                'replyRows' => $replyRows,
                'replyUserMap' => $replyUserMap,
                'isAdmin' => $isAdmin,
                'isLogin' => $uid > 0,
                'title' => __('complains.text_complain'),
                'replyBoxHtml' => $replyBoxHtml,
            ])]);
    }

    private function complainCompose(Request $request, int $uid): View|RedirectResponse
    {
        $captchaHtml = Captcha::renderHtml(layout: 'grid');

        return $this->renderPage($request, 'complains', false, [
            'vm' => ComplainsPageViewModel::fromPageData([
                'mode' => 'compose',
                'title' => __('complains.text_complain'),
                'captchaHtml' => $captchaHtml,
            ])]);
    }
}
