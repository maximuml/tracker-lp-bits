<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Enums\Permission\PermissionEnum;
use App\Http\Requests\StoreCommentRequest;
use App\Http\Requests\UpdateCommentRequest;
use App\Models\User;
use App\Repositories\CommentRepository;
use App\Services\CommentService;
use App\Services\PermissionChecker;
use App\Support\Cast;
use App\Support\Http\SafeReturnUrl;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WebCommentController extends Controller
{
    private CommentRepository $commentRepository;

    public function __construct(private readonly PermissionChecker $permissionChecker, private readonly CommentService $commentService, CommentRepository $commentRepository)
    {
        $this->commentRepository = $commentRepository;
    }

    public function create(Request $request): View
    {
        $type = $this->type($request);
        $parentId = $this->parentId($request);

        $this->commentService->authorizeComment($this->currentUser(), $type, $parentId);

        $parent = $this->commentRepository->getParent($parentId, $type);
        if (! $parent) {
            abort(404, __('comment.std_no_torrent_id'));
        }

        $composeType = 'reply';
        $body = '';
        if ($request->input('sub') === 'quote') {
            $commentId = Cast::toInt($request->input('cid', 0));
            if ($commentId <= 0) {
                abort(404, __('comment.std_no_comment_id'));
            }
            $quote = $this->commentRepository->getQuote($commentId, $type, $parentId);
            if (! $quote) {
                abort(404, __('comment.std_no_comment_id'));
            }
            $body = $this->buildQuote($quote);
            $composeType = 'quote';
        }

        $returnUrl = $this->buildScript($type, $parentId);
        $headTitle = __('comment.head_add_comment_to').Cast::toStr($parent['name'] ?? null);
        $pageTitle = view('components.title-link', ['before' => __('comment.text_add_comment_to'), 'url' => $returnUrl, 'text' => $parent['name']])->render();
        $formAction = $this->legacyAction('add', ['type' => $type]);

        return view('comments.create', compact('headTitle', 'pageTitle', 'formAction', 'composeType', 'body', 'parentId'));
    }

    public function store(StoreCommentRequest $request): RedirectResponse
    {
        $type = Cast::toStr($request->validated('type'));
        $parentId = Cast::toInt($request->validated('pid'));
        $body = trim(Cast::toStr($request->validated('body')));

        if ($body === '') {
            abort(403, __('comment.std_comment_body_empty'));
        }

        $user = $this->currentUser();

        $newId = $this->commentService->post($user, $type, $parentId, $body);

        return redirect($this->buildScript($type, $parentId).'#'.$newId);
    }

    public function edit(Request $request, int $commentId): View
    {
        $type = $this->type($request);

        $arr = $this->commentRepository->getForEdit($commentId, $type);
        if (! $arr) {
            abort(404, __('comment.std_invalid_id'));
        }

        $user = $this->currentUser();
        if (Cast::toInt($arr['user']) !== (int) $user->id && ! $this->permissionChecker->userCan(PermissionEnum::COM_MANAGE->value, false, (int) $user->id)) {
            abort(403, __('comment.std_permission_denied'));
        }

        $parentId = Cast::toInt($arr['parent_id']);
        $returnUrl = $this->buildScript($type, $parentId);
        $headTitle = __('comment.head_edit_comment_to').Cast::toStr($arr['name'] ?? null);
        $pageTitle = view('components.title-link', ['before' => __('comment.text_edit_comment_to'), 'url' => $returnUrl, 'text' => $arr['name']])->render();
        $formAction = $this->legacyAction('edit', ['type' => $type, 'cid' => $commentId]);
        $returnto = SafeReturnUrl::filter(Cast::toStr($request->headers->get('referer') ?? ''), $returnUrl);
        $body = Cast::toStr($arr['text']);
        $composeType = 'edit';

        return view('comments.edit', compact('headTitle', 'pageTitle', 'formAction', 'returnto', 'composeType', 'body'));
    }

    public function update(UpdateCommentRequest $request, int $commentId): RedirectResponse
    {
        $type = Cast::toStr($request->validated('type'));
        $body = trim(Cast::toStr($request->validated('body')));

        if ($body === '') {
            abort(403, __('comment.std_comment_body_empty'));
        }

        $user = $this->currentUser();

        $arr = $this->commentRepository->getForEdit($commentId, $type);
        if (! $arr) {
            abort(404, __('comment.std_invalid_id'));
        }
        if (Cast::toInt($arr['user']) !== (int) $user->id && ! $this->permissionChecker->userCan(PermissionEnum::COM_MANAGE->value, false, (int) $user->id)) {
            abort(403, __('comment.std_permission_denied'));
        }

        $this->commentRepository->update($commentId, $body, (int) $user->id);
        $this->commentService->deleteCache($type, Cast::toInt($arr['parent_id']));

        $defaultUrl = $this->buildScript($type, Cast::toInt($arr['parent_id']));
        $returnto = Cast::toStr($request->validated('returnto', ''));

        return redirect(SafeReturnUrl::filter(trim($returnto), $defaultUrl));
    }

    public function deleteConfirm(Request $request, int $commentId): View
    {
        $type = $this->type($request);

        $user = $this->currentUser();
        if (! $this->permissionChecker->userCan(PermissionEnum::COM_MANAGE->value, false, (int) $user->id)) {
            abort(403, __('comment.std_permission_denied'));
        }

        $arr = $this->commentRepository->getForDelete($commentId, $type);
        if (! $arr) {
            abort(404, __('comment.std_invalid_id'));
        }

        $referer = Cast::toStr($request->headers->get('referer') ?? '');
        $formAction = $this->legacyAction('delete', ['type' => $type, 'cid' => $commentId]);
        $heading = __('comment.std_delete_comment');
        $message = __('comment.std_delete_comment_note');
        $confirmLabel = (string) __('comment.std_here');
        $confirmSuffix = (string) __('comment.std_if_sure');
        $cancelLabel = $this->lang('text_back');
        $cancelUrl = SafeReturnUrl::filter($referer, $this->buildScript($type, Cast::toInt($arr['pid'])));
        $returnto = $referer === '' ? '' : SafeReturnUrl::filter($referer, $this->buildScript($type, Cast::toInt($arr['pid'])));

        return view('comments.delete', compact('heading', 'message', 'formAction', 'commentId', 'confirmLabel', 'confirmSuffix', 'cancelLabel', 'cancelUrl', 'type', 'returnto'));
    }

    public function destroy(Request $request, int $commentId): RedirectResponse
    {
        $type = $this->type($request);

        $user = $this->currentUser();
        if (! $this->permissionChecker->userCan(PermissionEnum::COM_MANAGE->value, false, (int) $user->id)) {
            abort(403, __('comment.std_permission_denied'));
        }

        $arr = $this->commentRepository->getForDelete($commentId, $type);
        if (! $arr) {
            abort(404, __('comment.std_invalid_id'));
        }

        $parentId = Cast::toInt($arr['pid']);
        $userPostId = Cast::toInt($arr['user']);

        if ($this->commentRepository->delete($commentId, $type, $parentId)) {
            $this->commentService->deleteCache($type, $parentId);
            $this->commentService->applyBonus('-', $userPostId);
        }

        $defaultUrl = $this->buildScript($type, $parentId);
        $returnto = Cast::toStr($request->input('returnto', ''));
        if ($returnto === '') {
            $returnto = Cast::toStr($request->headers->get('referer') ?? '');
        }

        return redirect(SafeReturnUrl::filter(trim($returnto), $defaultUrl));
    }

    public function original(Request $request, int $commentId): View
    {
        $type = $this->type($request);

        $user = $this->currentUser();
        if (! $this->permissionChecker->userCan(PermissionEnum::COM_MANAGE->value, false, (int) $user->id)) {
            abort(403, __('comment.std_permission_denied'));
        }

        $arr = $this->commentRepository->getForViewOriginal($commentId, $type);
        if (! $arr) {
            abort(404, __('comment.std_invalid_id'));
        }

        $parentId = Cast::toInt($arr[$type] ?? null);
        $defaultUrl = $this->buildScript($type, $parentId);
        $returnto = SafeReturnUrl::filter(Cast::toStr($request->headers->get('referer') ?? ''), $defaultUrl);

        return view('comments.original', compact('arr', 'commentId', 'returnto'));
    }

    private function currentUser(): User
    {
        $user = Auth::guard('nexus-web')->user();
        if (! $user instanceof User) {
            abort(403, __('comment.std_permission_denied'));
        }

        return $user;
    }

    private function type(Request $request): string
    {
        $type = $request->input('type');
        if (! in_array($type, ['torrent', 'offer'], true)) {
            abort(404, __('comment.std_unknown_action'));
        }

        return Cast::toStr($type);
    }

    private function parentId(Request $request): int
    {
        $pid = Cast::toInt($request->input('pid', 0));
        if ($pid <= 0) {
            abort(404, __('comment.std_no_torrent_id'));
        }

        return $pid;
    }

    /** @param array<int|string, mixed> $quote */
    private function buildQuote(array $quote): string
    {
        $viewer = $this->currentUser();
        $hideAuthor = ! empty($quote['anonymous'])
            && Cast::toInt($quote['user']) !== (int) $viewer->id
            && ! Permission::canViewAnonymous($viewer);
        $author = $hideAuthor ? (string) __('functions.text_anonymous') : Cast::toStr($quote['username'] ?? null);

        return '[quote='.$author.']'.Cast::toStr($quote['text'] ?? null).'[/quote]';
    }

    private function buildScript(string $type, int $parentId): string
    {
        return $this->commentService->buildScript($type, $parentId);
    }

    /** @param array<string, mixed> $query */
    private function legacyAction(string $action, array $query): string
    {
        $query = ['action' => $action] + $query;

        return '/comment?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function lang(string $key): string
    {
        return (string) __('comment.'.$key);
    }
}
