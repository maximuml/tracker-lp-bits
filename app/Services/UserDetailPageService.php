<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Permission;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\Contracts\SeedBonusServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UserAcceptPms;
use App\Models\HitAndRun;
use App\Models\User;
use App\Models\UserMeta;
use App\Repositories\HitAndRunRepository;
use App\Repositories\UserDetailRepository;
use App\Support\AssetAppender;
use App\Support\Config\SiteConfig;
use App\Support\Country;
use App\Support\Env;
use App\Support\Format;
use App\Support\Html\SafeHtml;
use App\Support\Locale;
use App\Support\Network;
use App\Support\Strings;
use App\Support\Url;
use App\Support\UserDisplay;
use App\Support\YesNo;
use App\ViewModels\UserDetailPageViewModel;
use Illuminate\Support\Carbon;

/**
 * Assembles UserDetailPageViewModel for the user details page —
 * extracted from UserDetailController::buildDetailsViewData().
 */
class UserDetailPageService
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserDetailRepository $userDetailRepository,
        private readonly HitAndRunRepository $hitAndRunRepository,
        private readonly SeedBonusServiceInterface $seedBonus,
        private readonly ActorContext $actor,
    ) {}

    /**
     * @param  array<int|string, mixed>  $user
     */
    public function build(int $id, array $user, ?User $userModel): UserDetailPageViewModel
    {
        $currentUser = $this->actor->toLegacyArray();
        $currentUserId = (int) ($this->actor->id);
        $isOwner = $currentUserId === $id;

        $canViewConfidential = Permission::can(PermissionEnum::VIEW_USER_CONFIDENTIAL_INFO);
        $canViewHistory = Permission::can(PermissionEnum::VIEW_USER_HISTORY);
        $canManageBasic = Permission::can(PermissionEnum::MANAGE_USER_BASIC_INFO);
        $canManageConfidential = Permission::can(PermissionEnum::MANAGE_USER_CONFIDENTIAL_INFO);
        $canViewTorrentHistory = Permission::can(PermissionEnum::TORRENT_HISTORY);
        $canViewInvite = Permission::can(PermissionEnum::VIEW_INVITE);
        $staffMember = Permission::can(PermissionEnum::STAFF_MEMBER);
        $currentClass = (int) UserDisplay::currentClass();

        $isFriend = $currentUserId > 0 ? $this->userDetailRepository->isFriend($currentUserId, $id) : false;
        $currentUserBlockedTarget = $currentUserId > 0 ? $this->userDetailRepository->isBlocked($currentUserId, $id) : false;
        $targetBlockedMe = $currentUserId > 0 ? $this->userDetailRepository->isBlocked($id, $currentUserId) : false;
        $currentUserIsFriendOfTarget = $currentUserId > 0 ? $this->userDetailRepository->isFriend($id, $currentUserId) : false;

        $showPmButton = false;
        $acceptPmsRaw = $user['acceptpms'] ?? null;
        $acceptPms = UserAcceptPms::fromStringSafe(is_scalar($acceptPmsRaw) ? (string) $acceptPmsRaw : '');
        if ($currentUserId !== $id) {
            if ($staffMember) {
                $showPmButton = true;
            } elseif ($acceptPms === UserAcceptPms::YES) {
                $showPmButton = ! $targetBlockedMe;
            } elseif ($acceptPms === UserAcceptPms::FRIENDS) {
                $showPmButton = $currentUserIsFriendOfTarget;
            }
        }

        $countryIdRaw = $user['country'] ?? null;
        $countryRow = Country::rowWithContext(is_int($countryIdRaw) || is_string($countryIdRaw) ? $countryIdRaw : 0);

        $locationInfo = [null, null];
        $locationInfoHtml = '';
        if (SiteConfig::current()->tweak->enableLocation()) {
            $userIpRaw = $user['ip'] ?? null;
            if (! empty($userIpRaw) && is_scalar($userIpRaw)) {
                $locationInfo = Network::ipLocationWithContext((string) $userIpRaw);
            }
            $locationInfoHtml = view('components.userdetails.location_info', ['locationInfo' => $locationInfo])->render();
        }

        $peerRows = $this->userDetailRepository->getPeers($id);
        $clientRows = [];
        foreach ($peerRows as $arr) {
            if ($canViewConfidential || $isOwner) {
                $clientRows[] = [
                    'agent' => Strings::userAgentClient($arr['agent']),
                    'ipv4' => $isOwner ? Strings::hidden(e($arr['ipv4'])) : $arr['ipv4'],
                    'ipv6' => $isOwner ? Strings::hidden(e($arr['ipv6'])) : $arr['ipv6'],
                    'port' => $arr['port'],
                ];
            } else {
                $clientRows[] = [
                    'agent' => Strings::userAgentClient($arr['agent']),
                    'ipv4' => '---',
                    'ipv6' => '---',
                    'port' => '---',
                ];
            }
        }
        $clientSelectHtml = $clientRows === []
            ? null
            : view('components.userdetails.clients', ['rows' => $clientRows]);

        $trueTraffic = $this->userDetailRepository->getTrueTraffic($id);

        $userIdRaw = $user['id'] ?? null;
        $userId = is_numeric($userIdRaw) ? (int) $userIdRaw : $id;
        $userManageSystemUrl = sprintf('%s/%s/user/users/%s', Url::schemeAndHost(false), Env::getString('FILAMENT_PATH', 'nexusphp'), $userId);

        [$migratedHelpPre, $migratedHelpPost] = array_pad(
            explode('%s', (string) __('userdetails.change_field_value_migrated'), 2),
            2,
            ''
        );
        $migratedHelp = view('components.userdetails.migrated_help', [
            'pre' => $migratedHelpPre,
            'post' => $migratedHelpPost,
            'url' => $userManageSystemUrl,
            'linkLabel' => (string) __('functions.text_management_system'),
        ]);

        $usernameHtml = UserDisplay::username($userId, true, false);
        $invitedByRaw = $user['invited_by'] ?? null;
        $invitedBy = is_numeric($invitedByRaw) ? (int) $invitedByRaw : 0;
        $invitedByHtml = $invitedBy > 0 ? UserDisplay::username($invitedBy) : SafeHtml::fromPlainText('');
        $avatarRaw = $user['avatar'] ?? null;
        $avatarHtml = $avatarRaw ? UserDisplay::avatarImageWithContext(trim(is_scalar($avatarRaw) ? (string) $avatarRaw : '')) : ''; // Audit3-7: no read-layer escaping — output layer escapes

        $joinWeeks = '';
        $addedRaw = $user['added'] ?? null;
        if ($addedRaw !== null && $addedRaw !== '0000-00-00 00:00:00' && $userModel instanceof User) {
            $joinWeeks = number_format(abs(Carbon::parse(is_scalar($addedRaw) ? (string) $addedRaw : '')->diffInWeeks()), 1).Locale::trans('nexus.time_units.week', [], null);
        }

        $shareRatio = null;
        $trueRatio = null;
        $trueDownload = (float) $trueTraffic['downloaded'];
        $trueUpload = (float) $trueTraffic['uploaded'];
        $userDownloadedRaw = $user['downloaded'] ?? null;
        $userDownloaded = is_numeric($userDownloadedRaw) ? (float) $userDownloadedRaw : 0.0;
        $userUploadedRaw = $user['uploaded'] ?? null;
        $userUploaded = is_numeric($userUploadedRaw) ? (float) $userUploadedRaw : 0.0;
        if ($userDownloaded > 0 && $trueDownload > 0) {
            $shareRatio = floor($userUploaded / $userDownloaded * 1000) / 1000;
            $trueRatio = floor($trueUpload / $trueDownload * 1000) / 1000;
        }

        $seedLeechRatio = null;
        $leechtimeRaw = $user['leechtime'] ?? null;
        $leechtime = is_numeric($leechtimeRaw) ? (float) $leechtimeRaw : 0.0;
        $seedtimeRaw = $user['seedtime'] ?? null;
        $seedtime = is_numeric($seedtimeRaw) ? (float) $seedtimeRaw : 0.0;
        if ($leechtime > 0) {
            $seedLeechRatio = floor($seedtime / $leechtime * 1000) / 1000;
        }

        $warned = YesNo::isYes($user['warned'] ?? null);
        $leechwarn = YesNo::isYes($user['leechwarn'] ?? null);
        $lastwarnedRaw = $user['lastwarned'] ?? null;
        $lastwarnedTs = $lastwarnedRaw !== null && $lastwarnedRaw !== ''
            ? strtotime(is_scalar($lastwarnedRaw) ? (string) $lastwarnedRaw : '')
            : false;
        $elapsedLastWarn = $lastwarnedTs !== false ? Format::getElapsedTime($lastwarnedTs) : '';
        $warnedUntilPretty = null;
        $warnedUntilRaw = $user['warneduntil'] ?? null;
        $warnedUntilTs = $warned && $warnedUntilRaw !== null && $warnedUntilRaw !== '0000-00-00 00:00:00'
            ? strtotime(is_scalar($warnedUntilRaw) ? (string) $warnedUntilRaw : '')
            : false;
        if ($warnedUntilTs !== false) {
            $warnedUntilPretty = Format::prettyTimeWithLocale($warnedUntilTs - time());
        }
        $leechwarnUntilPretty = null;
        $leechwarnUntilRaw = $user['leechwarnuntil'] ?? null;
        $leechwarnUntilTs = $leechwarn ? strtotime(is_scalar($leechwarnUntilRaw) ? (string) $leechwarnUntilRaw : '') : false;
        if ($leechwarnUntilTs !== false) {
            $leechwarnUntilPretty = Format::prettyTimeWithLocale($leechwarnUntilTs - time());
        }
        $userClassRaw = $user['class'] ?? null;
        $canRemoveLeechWarn = $leechwarn && $canManageBasic && (is_numeric($userClassRaw) ? (int) $userClassRaw : 0) < $currentClass;
        if ($canRemoveLeechWarn) {
            AssetAppender::js(sprintf(<<<'JS'
document.getElementById('remove-leech-warn').addEventListener('click', function () {
    if (!window.confirm(%s)) {
        return
    }
    var params = {uid: this.getAttribute('data-uid')}
    nativePost('/web/users/leech-warn/remove', params, function (response) {
        console.log(response)
        if (response.ret == 0) {
            location.reload()
        } else {
            alert(response.msg)
        }
    })
})
JS, \json_encode(__('userdetails.sure_to_remove_leech_warn'))), 'footer', false);
        }

        $warnedByHtml = null;
        $warnedByRaw = $user['warnedby'] ?? null;
        if (($user['timeswarned'] ?? 0) > 0 && $warnedByRaw !== 'System') {
            $arr = $this->userDetailRepository->getWarnedBy(is_numeric($warnedByRaw) ? (int) $warnedByRaw : 0);
            if ($arr !== null) {
                $warnedByHtml = view('components.userdetails.warned_by', [
                    'userHtml' => UserDisplay::username($arr['id']),
                ]);
            }
        }

        $bonusTableHtml = SafeHtml::fromPlainText('');
        if ($canManageBasic && $user['class'] < UserDisplay::currentClass()) {
            $bonusTable = $this->seedBonus->buildBonusTableForUser($user);
            $bonusTableRaw = $bonusTable['table'] ?? null;
            $bonusTableHtml = $bonusTableRaw instanceof SafeHtml ? $bonusTableRaw : SafeHtml::fromPlainText('');
        }

        $hrStatusHtml = SafeHtml::fromPlainText('');
        if (($isOwner || $canViewHistory) && HitAndRun::getIsEnabled()) {
            $hrStatusHtml = $this->hitAndRunRepository->getStatusStatsHtml((int) $id);
        }

        $ipHistoryCount = $canViewConfidential ? $this->userDetailRepository->getIplogCount($id) : 0;

        AssetAppender::js(<<<JS
document.body.addEventListener("click", function (e) {
    if (!e.target || !e.target.matches || !e.target.matches(".nexus-pagination a")) return;
    e.preventDefault()
    var link = e.target
    var box = link.closest("[data-type]")
    var type = box.getAttribute("data-type");
    var url = link.getAttribute("href") + "&userid={$userId}&type=" + type;
    ajax.fetchText(url).then(function (result) {
        box.innerHTML = result
    })
})
JS, 'footer', false);

        $metas = $this->userRepository->listMetas($id);
        $userProps = [];
        $triggerId = '';

        $metaKey = UserMeta::META_KEY_CHANGE_USERNAME;
        if ($metas->has($metaKey)) {
            $triggerId = "consume-$metaKey";
            $changeUsernameCards = $metas->get($metaKey);
            $firstUsernameCard = $changeUsernameCards !== null ? $changeUsernameCards->first() : null;
            $cardName = $firstUsernameCard !== null ? $firstUsernameCard->meta_key_text : '';
            $userProps[] = view('components.userdetails.prop', [
                'name' => $cardName,
                'detail' => $changeUsernameCards !== null ? $changeUsernameCards->count() : 0,
                'consumeLabel' => (string) __('userdetails.consume'),
                'triggerId' => $isOwner ? $triggerId : '',
            ]);
            if ($isOwner) {
                $consumeLabel = __('userdetails.consume');
                AssetAppender::html(
                    view('components.userdetails.consume_template', [
                        'metaKey' => $metaKey,
                        'metaKeyLabel' => (string) __('userdetails.meta_key_change_username_username'),
                    ])->render(),
                    'footer',
                );
                AssetAppender::js(<<<JS
document.getElementById('{$triggerId}').addEventListener("click", function () {
    layer.open({
        type: 1,
        title: "{$consumeLabel} {$cardName}",
        content: document.getElementById('nx-layer-src-{$metaKey}').content,
        btn: ['OK'],
        btnAlign: 'c',
        yes: function () {
            var form = document.getElementById('layer-form-{$metaKey}')
            var params = serializeForm(form)
            nativePost('/web/benefits/consume', params, function (response) {
                console.log(response)
                if (response.ret != 0) {
                    layer.alert(response.msg)
                    return
                }
                window.location.reload()
            })
        }
    })
})
JS, 'footer', false);
            }
        }

        $metaKey = UserMeta::META_KEY_PERSONALIZED_USERNAME;
        if ($metas->has($metaKey)) {
            $rainbowGroup = $metas->get($metaKey);
            $rainbowID = $rainbowGroup !== null ? $rainbowGroup->first() : null;
            if ($rainbowID !== null && $rainbowID->isValid()) {
                $userProps[] = view('components.userdetails.prop', [
                    'name' => $rainbowID->metaKeyText,
                    'detail' => $rainbowID->getDeadlineText(),
                    'consumeLabel' => '',
                    'triggerId' => '',
                ]);
            }
        }

        return new UserDetailPageViewModel(
            id: $id,
            user: $user,
            userModel: $userModel,
            torrentcomments: $this->userDetailRepository->getCommentCount($id),
            forumposts: $this->userDetailRepository->getPostCount($id),
            temporaryInviteCount: $userModel instanceof User ? $this->userDetailRepository->getTemporaryInviteCount($userModel) : 0,
            modcomment: $this->userDetailRepository->getModComment($id),
            bonuscomment: $this->userDetailRepository->getBonusComment($id),
            isOwner: $isOwner,
            currentUser: $currentUser,
            canViewConfidential: $canViewConfidential,
            canViewHistory: $canViewHistory,
            canManageBasic: $canManageBasic,
            canManageConfidential: $canManageConfidential,
            canViewTorrentHistory: $canViewTorrentHistory,
            canViewInvite: $canViewInvite,
            currentClass: $currentClass,
            isFriend: $isFriend,
            currentUserBlockedTarget: $currentUserBlockedTarget,
            targetBlockedMe: $targetBlockedMe,
            currentUserIsFriendOfTarget: $currentUserIsFriendOfTarget,
            showPmButton: $showPmButton,
            countryFlagPic: is_scalar($countryRow['flagpic'] ?? null) ? (string) $countryRow['flagpic'] : '',
            countryName: is_scalar($countryRow['name'] ?? null) ? (string) $countryRow['name'] : '',
            locationInfo: $locationInfo,
            locationInfoHtml: $locationInfoHtml,
            clientSelectHtml: $clientSelectHtml,
            trueTraffic: $trueTraffic,
            trueDownload: $trueDownload,
            trueUpload: $trueUpload,
            shareRatio: $shareRatio,
            trueRatio: $trueRatio,
            seedLeechRatio: $seedLeechRatio,
            joinWeeks: $joinWeeks,
            warned: $warned,
            leechwarn: $leechwarn,
            canRemoveLeechWarn: $canRemoveLeechWarn,
            elapsedLastWarn: $elapsedLastWarn,
            warnedUntilPretty: $warnedUntilPretty,
            leechwarnUntilPretty: $leechwarnUntilPretty,
            warnedByHtml: $warnedByHtml,
            migratedHelp: $migratedHelp,
            userManageSystemUrl: $userManageSystemUrl,
            usernameHtml: $usernameHtml,
            invitedByHtml: $invitedByHtml,
            avatarHtml: $avatarHtml,
            bonusTableHtml: $bonusTableHtml,
            hrStatusHtml: $hrStatusHtml,
            ipHistoryCount: $ipHistoryCount,
            torrentListSections: [
                ['type' => 'uploaded', 'label' => __('userdetails.row_uploaded_torrents')],
                ['type' => 'seeding', 'label' => __('userdetails.row_current_seeding')],
                ['type' => 'leeching', 'label' => __('userdetails.row_current_leeching')],
                ['type' => 'completed', 'label' => __('userdetails.row_completed_torrents')],
                ['type' => 'incomplete', 'label' => __('userdetails.row_incomplete_torrents')],
            ],
            userProps: $userProps,
            triggerId: $triggerId,
        );
    }
}
