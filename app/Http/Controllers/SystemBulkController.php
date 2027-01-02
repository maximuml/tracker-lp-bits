<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\AccessGate;
use App\Auth\AuthContext;
use App\Auth\Permission;
use App\Contracts\Repositories\UserModerationRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Http\Requests\SendInviteRequest;
use App\Http\Requests\SystemUpdateRequest;
use App\Models\Invite;
use App\Models\Setting;
use App\Repositories\InviteRepository;
use App\Repositories\ModerationRepository;
use App\Repositories\UserDetailRepository;
use App\Services\PermissionChecker;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Email;
use App\Support\Locale;
use App\Support\Lock;
use App\Support\Logger;
use App\Support\Mail;
use App\Support\SafeExceptionMessage;
use App\Support\SetlistLookup;
use App\Support\Url;
use App\Support\Validators;
use App\ViewModels\Email\InviteEmailViewModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class SystemBulkController extends BasePageController
{
    private UserModerationRepositoryInterface $userModerationRepository;

    private ActorContext $actor;

    private ?NexusCache $cache;

    public function __construct(private readonly ModerationRepository $moderationRepository, private readonly PermissionChecker $permissionChecker, private readonly InviteRepository $inviteRepository, private readonly UserDetailRepository $userDetailRepository,
        UserModerationRepositoryInterface $userModerationRepository,
        ActorContext $actor,
        ?NexusCache $cache,
        private readonly AccessGate $accessGate,
    ) {
        $this->userModerationRepository = $userModerationRepository;
        $this->actor = $actor;
        $this->cache = $cache;
    }

    public function sendInvite(SendInviteRequest $request): Response|RedirectResponse
    {
        if ($this->actor->isGuest()) {
            $qs = $request->getQueryString();

            return redirect('/takeinvite.php'.($qs ? '?'.$qs : ''));
        }

        $currentUserId = (int) ($this->actor->id);
        $lockName = sprintf('takeinvite:%s', $currentUserId);
        $lock = new Lock($lockName, 10);
        if (! $lock->get()) {
            $errMsg = Locale::trans('nexus.do_not_repeat', [], null);

            return $this->abortResponse($errMsg, $errMsg);
        }

        try {
            $this->accessGate->registrationCheck('invitesystem', true, false, AuthContext::current());

            $userRep = $this->userModerationRepository;
            try {
                $sendText = $userRep->getInviteBtnText($currentUserId);
            } catch (\Exception $exception) {

                return $this->abortResponse(__('takeinvite.std_error'), SafeExceptionMessage::message($exception));
            }

            $email = trim((string) $request->post('email'));
            $email = Email::sanitizeForDisplay($email);
            $preRegisterUsername = (string) $request->post('pre_register_username');
            $isPreRegisterEmailAndUsername = SiteConfig::current()->system->isInvitePreEmailAndUsername();

            if (strlen($preRegisterUsername) > 12) {
                return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_username_too_long'));
            }
            if (! $email) {
                return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_must_enter_email'));
            }
            if (! Email::isWellFormed($email)) {
                return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_invalid_email_address'));
            }

            $body = trim(strip_tags((string) $request->post('body')));
            if (! $body) {
                return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_must_enter_personal_message'));
            }

            if ($isPreRegisterEmailAndUsername) {
                if (empty($preRegisterUsername)) {
                    return $this->abortResponse(
                        __('takeinvite.head_invitation_failed'),
                        Locale::trans('invite.require_pre_register_username', [], null)
                    );
                }
                if (! Validators::isUsername($preRegisterUsername)) {
                    return $this->abortResponse(
                        __('takeinvite.head_invitation_failed'),
                        Locale::trans('user.username_invalid', ['username' => $preRegisterUsername], null)
                    );
                }
                if ($this->userDetailRepository->findByUsername($preRegisterUsername, ['id']) !== null) {
                    return $this->abortResponse(
                        __('takeinvite.head_invitation_failed'),
                        Locale::trans('user.username_already_exists', ['username' => $preRegisterUsername], null)
                    );
                }
            }

            if ($this->userDetailRepository->findByEmail($email, ['id']) !== null) {
                return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_email_address').htmlspecialchars($email).__('takeinvite.std_is_in_use'));
            }
            if ($this->inviteRepository->existsForInvitee($email)) {
                return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_invitation_already_sent_to').htmlspecialchars($email).__('takeinvite.std_await_user_registeration'));
            }

            $hashPost = (string) $request->post('hash');
            if ($hashPost === '') {
                return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_must_select_invite'));
            }

            $hashRecord = null;
            $timeNow = defined('TIMENOW') ? (int) constant('TIMENOW') : time();
            if ($hashPost === 'permanent') {
                // Use CSPRNG for invite token generation (T-08)
                // Legacy: md5(mt_rand(1, 10000).username.time.passhash) — not CSPRNG, leaked passhash
                $hash = bin2hex(random_bytes(32));
            } else {
                $hashRecord = $this->inviteRepository->findByInviterAndHash($currentUserId, $hashPost);
                if (! $hashRecord instanceof Invite) {
                    return $this->abortResponse(__('takeinvite.head_invitation_failed'), ('Hash does not exist.'));
                }
                if ($hashRecord->invitee !== '') {
                    return $this->abortResponse(__('takeinvite.head_invitation_failed'), 'hash '.__('takeinvite.std_is_in_use'));
                }
                if ($hashRecord->expired_at !== null && $hashRecord->expired_at->lt(now())) {
                    return $this->abortResponse(__('takeinvite.head_invitation_failed'), ('Hash expired.'));
                }
                $hash = $hashPost;
            }

            $siteName = Setting::getSiteName();
            $title = $siteName.__('takeinvite.mail_tilte');
            $signupUrl = Url::schemeAndHost(Url::isSecure())."/signup?type=invite&invitenumber=$hash";
            $reportMail = SiteConfig::current()->main->reportEmail();
            $inviteTimeout = (string) SiteConfig::current()->main->inviteTimeout();

            $message = nl2br(view('emails.invite', ['vm' => new InviteEmailViewModel(
                senderUsername: $this->actor->username,
                signupUrl: $signupUrl,
                inviteTimeout: $inviteTimeout,
                personalBody: $body,
                siteName: $siteName,
                reportMail: $reportMail,
            )])->render());

            $update = [
                'invitee' => $email,
                'time_invited' => now(),
                'valid' => 1,
            ];
            if ($isPreRegisterEmailAndUsername) {
                $update['pre_register_email'] = $email;
                $update['pre_register_username'] = $preRegisterUsername;
            }

            // Audit5 N36: the quota and the invite row are committed before the
            // mail — it must never carry a link that does not exist — and
            // given back when the send fails. No row lock is held while SMTP
            // is talking.
            $previous = $hashRecord instanceof Invite
                ? array_intersect_key($hashRecord->getAttributes(), $update)
                : [];
            $reserved = DB::transaction(function () use ($hashRecord, $update, $currentUserId, $hash): bool {
                if ($hashRecord instanceof Invite) {
                    return $hashRecord->update($update);
                }
                if ($this->inviteRepository->decrementInvites($currentUserId) !== 1) {
                    return false;
                }

                return $this->inviteRepository->insertInvites([[
                    'inviter' => $currentUserId,
                    'hash' => $hash,
                ] + array_merge($update, ['time_invited' => now()->toDateTimeString()])]);
            });
            if (! $reserved) {
                return $this->abortResponse(
                    __('takeinvite.head_invitation_failed'),
                    __('takeinvite.std_no_invites_left')
                );
            }

            $sendResult = false;
            try {
                $sendResult = Mail::sentLegacy(
                    $email,
                    $siteName,
                    SiteConfig::current()->main->siteEmail(),
                    $title,
                    $message,
                    'invitesignup',
                    false,
                    false,
                    '',
                    'UTF-8'
                );
            } finally {
                if ($sendResult !== true) {
                    $this->inviteRepository->releaseReservation($currentUserId, $hash, $previous);
                }
            }
        } finally {
            $lock->release();
        }

        // Audit5 N35: the redirect used to claim sent=1 even when the mail
        // never left and no invite was created.
        if ($sendResult !== true) {
            return $this->abortResponse(__('takeinvite.head_invitation_failed'), __('takeinvite.std_error'));
        }

        return redirect('/web/invite?id='.$currentUserId.'&sent=1');
    }

    public function systemUpdate(SystemUpdateRequest $request): Response|RedirectResponse
    {
        if ($this->actor->isGuest()) {
            $qs = $request->getQueryString();

            return redirect('/takeupdate.php'.($qs ? '?'.$qs : ''));
        }

        $currentUserId = (int) ($this->actor->id);
        if (! $this->permissionChecker->userCan(PermissionEnum::STAFF_MEMBER->value, false, $currentUserId)) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $delreport = (array) $request->post('delreport');
        if (empty($delreport)) {

            return $this->abortResponse('Error', __('functions.select_at_least_one_record'));
        }

        $delreportIds = array_map('intval', array_filter($delreport, 'is_numeric'));
        if (empty($delreportIds)) {
            return $this->abortResponse('Error', 'Invalid report ids.');
        }

        if ($request->post('setdealt')) {
            $this->moderationRepository->markReportsDealt($delreportIds, $currentUserId);
            $this->cache?->forget('staff_new_report_count', true);
        } elseif ($request->post('delete')) {
            $this->moderationRepository->deleteReports($delreportIds);
            $this->cache?->forget('staff_new_report_count', true);
            $this->cache?->forget('staff_report_count', true);
        }

        return redirect('/web/reports');
    }

    public function setlistLookup(Request $request): JsonResponse
    {
        $name = trim(Cast::toStr($request->input('name', '')));
        $url = trim(Cast::toStr($request->input('url', '')));

        if ($name === '' && $url === '') {
            return response()->json(['success' => false, 'error' => 'Torrent name or setlist URL is required.']);
        }

        if ($url !== '') {
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            if (! in_array(strtolower($host), ['www.setlist.fm', 'setlist.fm'], true)) {
                return response()->json(['success' => false, 'error' => 'Only setlist.fm URLs are allowed.']);
            }
        }

        // Each lookup fans out to ~10 parallel outbound r.jina.ai fetches —
        // open to every authenticated account that is free DoS
        // amplification. Upload permission is the legitimate audience and
        // is revocable on abuse. The gate sits after input validation but
        // before any outbound request.
        if (! Permission::can(PermissionEnum::UPLOAD)) {
            return response()->json(['success' => false, 'error' => 'Permission denied.'], 403);
        }

        try {
            if ($url !== '') {
                $result = SetlistLookup::fromUrl($url);
            } else {
                $result = SetlistLookup::fromTorrentName($name);
            }

            return response()->json($result);
        } catch (\Throwable $e) {
            Logger::writeWithContext((string) ($e->getMessage()."\n".$e->getTraceAsString()), (string) 'error', (bool) false);

            return response()->json(['success' => false, 'error' => 'Setlist lookup failed.']);
        }
    }
}
