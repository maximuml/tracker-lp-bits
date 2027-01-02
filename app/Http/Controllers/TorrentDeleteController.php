<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\BonusLedgerServiceInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\BusinessType;
use App\Enums\Permission\PermissionEnum;
use App\Http\Requests\DeleteTorrentRequest;
use App\Http\Requests\FastDeleteTorrentRequest;
use App\Models\Torrent;
use App\Repositories\MessageRepository;
use App\Services\PermissionChecker;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Http\SafeReturnUrl;
use App\Support\Locale;
use App\Support\Log;
use App\Support\TorrentOps;
use App\ViewModels\DeletePageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

class TorrentDeleteController extends BasePageController
{
    public function __construct(private readonly PermissionChecker $permissionChecker, private readonly MessageRepository $messageRepository,
        private readonly ActorContext $actor,
        private readonly TorrentRepositoryInterface $torrentRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly BonusLedgerServiceInterface $ledger,
    ) {}

    public function fastDeleteTorrent(FastDeleteTorrentRequest $request): Response|RedirectResponse
    {
        if ($this->actor->isGuest()) {
            $qs = $request->getQueryString();

            return redirect('/fastdelete'.($qs ? '?'.$qs : ''));
        }

        $currentUserId = (int) ($this->actor->id);

        $id = Cast::toInt($request->input('id'));
        if ($id <= 0) {
            return $this->abortResponse(__('fastdelete.std_delete_failed'), __('fastdelete.std_missing_form_data'));
        }

        if (! $this->permissionChecker->userCan(PermissionEnum::TORRENT_MANAGE->value, false, $currentUserId)
            || ! $this->permissionChecker->userCan(PermissionEnum::TORRENT_DELETE->value, false, $currentUserId)) {
            return $this->abortResponse(__('fastdelete.std_delete_failed'), __('fastdelete.text_no_permission'));
        }

        $torrent = $this->torrentRepository->findById($id, ['name', 'owner', 'seeders', 'anonymous']);
        if (! $torrent instanceof Torrent) {
            return redirect('/web/torrents');
        }
        $ownerId = (int) ($torrent->owner ?? 0);
        $name = (string) ($torrent->name ?? '');
        $anonymous = (int) ($torrent->anonymous ?? false);

        $sure = $request->input('sure');
        if (empty($sure)) {
            return $this->abortResponse(
                __('fastdelete.std_delete_torrent'),
                view('fastdelete.confirm-form', ['id' => $id])->render(),
                false
            );
        }

        // The row lock inside deleteTorrents() serializes a concurrent
        // double-delete: the loser gets [] and must not deduct the upload
        // bonus or send the PM a second time.
        if (TorrentOps::deleteTorrents($id, false) === []) {
            return redirect('/web/torrents');
        }

        $uploadtorrentBonus = (float) SiteConfig::current()->bonus->uploadTorrent();
        $this->ledger->revoke($ownerId, $uploadtorrentBonus, BusinessType::BONUS_REVERSAL, 'Upload torrent bonus revoked');

        if ($anonymous == 1 && $currentUserId == $ownerId) {
            Log::writeWithContext("Torrent $id ({$name}) was deleted by its anonymous uploader", 'normal');
        } else {
            Log::writeWithContext("Torrent $id ({$name}) was deleted by {$this->actor->username}", 'normal');
        }

        if ($currentUserId != $ownerId && $this->userRepository->existsById($ownerId)) {
            $locale = Locale::userLocale($ownerId);
            $dt = date('Y-m-d H:i:s');
            $subject = Locale::trans('torrent.msg_torrent_deleted', [], $locale);
            $msg = Locale::trans('torrent.msg_the_torrent_you_uploaded', [], $locale)
                .$name
                .Locale::trans('torrent.msg_was_deleted_by', ['admin' => $this->actor->username], $locale);
            $this->messageRepository->add([
                'sender' => null,
                'receiver' => $ownerId,
                'subject' => $subject,
                'msg' => $msg,
                'added' => $dt,
            ]);
        }

        return redirect('/web/torrents');
    }

    public function deleteTorrent(DeleteTorrentRequest $request): View|RedirectResponse|Response
    {
        if ($this->actor->isGuest()) {
            $qs = $request->getQueryString();

            return redirect('/delete'.($qs ? '?'.$qs : ''));
        }

        $currentUserId = (int) ($this->actor->id);

        if ($request->query('id') !== null) {
            return $this->abortResponse('Party is over!', "This trick doesn't work anymore. You need to click the button!");
        }

        $id = $request->post('id');
        if ($id === null) {
            return $this->abortResponse(__('delete.std_delete_failed'), __('delete.std_missing_form_date'));
        }

        $id = (int) $id;
        if ($id <= 0) {
            return $this->renderPage($request, 'delete', true, ['vm' => new DeletePageViewModel]);
        }

        if (! $this->permissionChecker->userCan(PermissionEnum::TORRENT_DELETE->value, false, $currentUserId)) {
            return $this->abortResponse(__('delete.std_delete_failed'), __('delete.std_not_owner'));
        }

        $torrent = $this->torrentRepository->findById($id, ['name', 'owner', 'seeders', 'anonymous']);
        if ($torrent === null) {
            return $this->renderPage($request, 'delete', true, ['vm' => new DeletePageViewModel]);
        }
        $ownerId = (int) ($torrent->owner ?? 0);
        $name = (string) ($torrent->name ?? '');
        $anonymous = (int) ($torrent->anonymous ?? false);

        if ($currentUserId != $ownerId && ! $this->permissionChecker->userCan(PermissionEnum::TORRENT_MANAGE->value, false, $currentUserId)) {
            return $this->abortResponse(__('delete.std_delete_failed'), __('delete.std_not_owner'));
        }

        $rt = Cast::toInt($request->post('reasontype'));
        if ($rt < 1 || $rt > 5) {
            return $this->abortResponse(__('delete.std_delete_failed'), (__('delete.std_invalid_reason')).$rt.'.');
        }

        $reason = (array) $request->post('reason');
        if ($rt == 1) {
            $reasonstr = 'Dead: 0 seeders, 0 leechers = 0 peers total';
        } elseif ($rt == 2) {
            $reasonstr = 'Dupe'.(! empty($reason[0]) ? ': '.trim(Cast::toStr($reason[0] ?? null)) : '!');
        } elseif ($rt == 3) {
            $reasonstr = 'Nuked'.(! empty($reason[1]) ? ': '.trim(Cast::toStr($reason[1] ?? null)) : '!');
        } elseif ($rt == 4) {
            if (empty($reason[2])) {
                return $this->abortResponse(__('delete.std_delete_failed'), __('delete.std_describe_violated_rule'));
            }
            $siteName = SiteConfig::current()->basic->siteName();
            $reasonstr = $siteName.' rules broken: '.trim(Cast::toStr($reason[2] ?? null));
        } else {
            if (empty($reason[3])) {
                return $this->abortResponse(__('delete.std_delete_failed'), __('delete.std_enter_reason'));
            }
            $reasonstr = trim(Cast::toStr($reason[3] ?? null));
        }

        // The row lock inside deleteTorrents() serializes a concurrent
        // double-delete: the loser gets [] and must not deduct the upload
        // bonus, log or send the PM a second time.
        if (TorrentOps::deleteTorrents($id, false) === []) {
            return $this->renderPage($request, 'delete', true, ['vm' => new DeletePageViewModel]);
        }

        if ($anonymous == 1 && $currentUserId == $ownerId) {
            Log::writeWithContext("Torrent $id ({$name}) was deleted by its anonymous uploader ($reasonstr)", 'normal');
        } else {
            Log::writeWithContext("Torrent $id ({$name}) was deleted by {$this->actor->username} ($reasonstr)", 'normal');
        }

        $uploadtorrentBonus = (float) SiteConfig::current()->bonus->uploadTorrent();
        $this->ledger->revoke($ownerId, $uploadtorrentBonus, BusinessType::BONUS_REVERSAL, 'Upload torrent bonus revoked');

        if ($currentUserId != $ownerId && $this->userRepository->existsById($ownerId)) {
            $dt = date('Y-m-d H:i:s');
            $locale = Locale::userLocale($ownerId);
            $subject = Locale::trans('torrent.msg_torrent_deleted', [], $locale);
            $msg = Locale::trans('torrent.msg_the_torrent_you_uploaded', [], $locale)
                .$name
                .Locale::trans('torrent.msg_was_deleted_by', [], $locale)
                ."[url=/userdetails?id=$currentUserId]{$this->actor->username}[/url]"
                .Locale::trans('torrent.msg_reason_is', [], $locale)
                .$reasonstr;
            $this->messageRepository->add([
                'sender' => null,
                'receiver' => $ownerId,
                'subject' => $subject,
                'msg' => $msg,
                'added' => $dt,
            ]);
        }

        $returnto = Cast::toStr($request->post('returnto'));

        return $this->renderPage($request, 'delete', true, [
            'vm' => new DeletePageViewModel(
                returnto: $returnto === '' ? '' : SafeReturnUrl::filter($returnto, '/web/index'),
                message: __('delete.text_torrent_deleted'),
            ),
        ]);
    }
}
