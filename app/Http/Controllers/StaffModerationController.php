<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\Repositories\RuleRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UsernameChangeType;
use App\Enums\UserPrivacy;
use App\Http\Requests\ModrulesRequest;
use App\Http\Requests\ModtaskRequest;
use App\Models\User;
use App\Repositories\MessageRepository;
use App\Repositories\ModtaskRepository;
use App\Repositories\UserDetailRepository;
use App\Support\Cache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Format;
use App\Support\Http\SafeReturnUrl;
use App\Support\Locale;
use App\Support\Log;
use App\Support\Network;
use App\Support\RequestValues;
use App\Support\Security\PasskeyGenerator;
use App\Support\Url;
use App\Support\User as SupportUser;
use App\Support\UserClass;
use App\Support\UserDisplay;
use App\Support\Validators;
use App\ViewModels\ModrulesPageViewModel;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class StaffModerationController extends BasePageController
{
    public function __construct(private readonly RuleRepositoryInterface $ruleRepository, private readonly MessageRepository $messageRepository, private readonly UserDetailRepository $userDetailRepository,
        private readonly ActorContext $actor,
        private readonly ModtaskRepository $modtaskRepository,
        private readonly PasskeyGenerator $passkeyGenerator,
    ) {}

    public function modtask(Request $request): Response|RedirectResponse
    {
        $deny = $this->modtaskPreamble();
        if ($deny !== null) {
            return $deny;
        }

        return $this->abortResponse('Error', 'Invalid action.');
    }

    public function modtaskSubmit(ModtaskRequest $request): Response|RedirectResponse
    {
        $deny = $this->modtaskPreamble();
        if ($deny !== null) {
            return $deny;
        }

        $currentUser = $this->actor->toLegacyArray();
        $currentUserId = (int) ($this->actor->id);
        $baseUrl = SiteConfig::current()->basic->baseUrl() ?: RequestValues::serverValue('HTTP_HOST', 'localhost');

        $action = (string) $request->post('action');

        if ($action === 'confirmuser') {
            $userId = (int) $request->post('userid');
            $confirm = (string) $request->post('confirm');
            if (! in_array($confirm, ['pending', 'confirmed'], true)) {
                return $this->abortResponse('Error', 'Invalid confirmation status.');
            }

            // Same hierarchy rule as edituser below: the operator must
            // outrank the target, otherwise a moderator could demote an
            // administrator to pending and lock them out.
            $target = $this->userDetailRepository->getUser($userId);
            if ($target === null || Cast::toInt($target['class'] ?? null) >= (int) UserDisplay::currentClass()) {
                Log::writeWithContext(
                    'User '.($this->actor->username)." (id: {$currentUserId}) is hacking user's profile. IP : ".Network::clientIp(),
                    'mod'
                );

                return $this->abortResponse('Error', 'Permission denied. For security reason, we logged this action');
            }

            $this->modtaskRepository->confirmUser($userId, $confirm);

            return redirect(Url::absolute($baseUrl).'/nexusphp/users?tableFilters[status][value]=pending');
        }

        if ($action !== 'edituser') {
            return $this->abortResponse('Error', 'Invalid action.');
        }

        $userId = (int) $request->post('userid');
        $userInfo = $this->userDetailRepository->findOrFailById($userId);

        $class = $userInfo->class;

        $warned = (string) ($request->post('warned') ?? '');
        $warnLength = (int) ($request->post('warnlength') ?? 0);
        $warnPm = (string) ($request->post('warnpm') ?? '');
        $title = (string) ($request->post('title') ?? '');
        $avatar = (string) ($request->post('avatar') ?? '');
        $uploadpos = $request->post('uploadpos') === 'yes';
        $downloadpos = $request->post('downloadpos') === 'yes';
        $privacy = (string) ($request->post('privacy') ?? 'normal');
        $forumpost = $request->post('forumpost') === 'yes';
        $supportlang = (string) ($request->post('supportlang') ?? '');
        $support = $request->post('support') === 'yes';
        $supportfor = (string) ($request->post('supportfor') ?? '');
        $stafffor = (string) ($request->post('staffduties') ?? '');

        if (! Validators::isId($userId) || ! SupportUser::isValidUserClass($class)) {
            return $this->abortResponse('Error', 'Bad user ID or class ID.');
        }
        if (UserDisplay::currentClass() <= $class) {
            return $this->abortResponse('Error', "You have no permission to change user's class to ".UserClass::name((int) $class, false, false, true).'. BTW, how do you get here?');
        }

        $target = $this->modtaskRepository->getUser($userId);
        if ($target === null) {
            Log::writeWithContext(
                'User '.($this->actor->username)." (id: {$currentUserId}) is hacking user's profile. IP : ".Network::clientIp(),
                'mod'
            );

            return $this->abortResponse('Error', 'Permission denied. For security reason, we logged this action');
        }

        $curUploadpos = $target->uploadpos;
        $curDownloadpos = $target->downloadpos;
        $curForumpost = $target->forumpost;
        $curClass = $target->class;
        $curWarned = $target->warned;

        $updateset = [
            'stafffor' => $stafffor,
            'uploadpos' => $uploadpos,
            'downloadpos' => $downloadpos,
            'forumpost' => $forumpost,
            'avatar' => $avatar,
            'title' => $title,
            'support' => $support,
            'supportfor' => $supportfor,
            'supportlang' => $supportlang,
        ];

        $userModifyLogs = [];

        if (Permission::can(PermissionEnum::MANAGE_USER_CONFIDENTIAL_INFO, $this->userDetailRepository->findOrFailById($currentUserId))) {
            $locale = Locale::userLocale($userId);
            $email = (string) ($request->post('email') ?? '');
            $username = (string) ($request->post('username') ?? '');

            if ($target->email !== $email) {
                $updateset['email'] = $email;
                $modifyLog = "Email changed from {$target->email} to {$email} by {$this->actor->username}.";
                Log::writeWithContext($modifyLog, 'mod');
                $userModifyLogs[] = $modifyLog;
                $subject = Locale::trans('user.msg_email_change', [], $locale);
                $msg = Locale::trans('user.msg_your_email_changed_from', [], $locale).$target->email.Locale::trans('user.msg_to_new', [], $locale).$email.Locale::trans('user.msg_by', [], $locale).$this->actor->username;
                $this->messageRepository->add([
                    'sender' => null,
                    'receiver' => $userId,
                    'subject' => $subject,
                    'msg' => $msg,
                    'added' => now(),
                ]);
            }

            if ($target->username !== $username) {
                $updateset['username'] = $username;
                $userModifyLogs[] = "Username changed from {$target->username} to {$username} by {$this->actor->username}";
                $subject = Locale::trans('user.msg_username_change', [], $locale);
                $msg = Locale::trans('user.msg_your_username_changed_from', [], $locale).$target->username.Locale::trans('user.msg_to_new', [], $locale).$username.Locale::trans('user.msg_by', [], $locale).$this->actor->username;
                $this->messageRepository->add([
                    'sender' => null,
                    'receiver' => $userId,
                    'subject' => $subject,
                    'msg' => $msg,
                    'added' => now(),
                ]);
                $this->userDetailRepository->insertUsernameChangeLog([
                    'uid' => $target->id,
                    'operator' => $this->actor->username,
                    'change_type' => UsernameChangeType::ADMIN->value,
                    'username_old' => $target->username,
                    'username_new' => $username,
                ]);
            }
        }

        $staffleaderClass = defined('UC_STAFFLEADER') ? \constant('UC_STAFFLEADER') : 0;
        if (UserDisplay::currentClass() == $staffleaderClass) {
            $locale = Locale::userLocale($userId);
            $donor = $request->post('donor') === 'yes';
            $donoruntil = $request->post('donoruntil') ?: null;
            $donated = (float) ($request->post('donated') ?? 0);
            $donatedCny = (float) ($request->post('donated_cny') ?? 0);
            $thisDonatedUsd = $donated - (float) $target->donated;
            $thisDonatedCny = $donatedCny - (float) $target->donated_cny;
            $memo = htmlspecialchars((string) $request->post('donation_memo'));

            if ($donated != (float) $target->donated || $donatedCny != (float) $target->donated_cny) {
                $this->modtaskRepository->addFund($userId, $thisDonatedUsd, $thisDonatedCny, $memo);
                $updateset['donated'] = $donated;
                $updateset['donated_cny'] = $donatedCny;
            }

            $updateset['donor'] = $donor;
            $updateset['donoruntil'] = $donoruntil;

            $nowStr = date('Y-m-d H:i:s');
            if (($donor !== (bool) $target->donor) && (($donor && $donoruntil && $donoruntil >= $nowStr) || (! $donor))) {
                $subject = Locale::trans('user.msg_your_donor_status_changed', [], $locale);
                $msg = Locale::trans('user.msg_donor_status_changed_by', [], $locale).$this->actor->username;
                $this->messageRepository->add([
                    'sender' => null,
                    'receiver' => $userId,
                    'subject' => $subject,
                    'msg' => $msg,
                    'added' => now(),
                ]);
                $userModifyLogs[] = "donor status changed by {$this->actor->username}. Current donor status: ".($donor ? 'yes' : 'no');
            }
        }

        if ($curClass >= UserDisplay::currentClass()) {
            Log::writeWithContext(
                'User '.($this->actor->username)." (id: {$currentUserId}) is hacking user's profile. IP : ".Network::clientIp(),
                'mod'
            );

            return $this->abortResponse('Error', 'Permission denied. For security reason, we logged this action');
        }

        if ($warned !== '' && (bool) $curWarned !== ($warned === 'yes')) {
            $updateset['warned'] = $warned === 'yes';
            $updateset['warneduntil'] = null;

            $locale = Locale::userLocale($userId);
            if ($warned === 'no') {
                $userModifyLogs[] = "Warning removed by {$this->actor->username}";
                $subject = Locale::trans('user.msg_warn_removed', [], $locale);
                $msg = Locale::trans('user.msg_your_warning_removed_by', [], $locale).$this->actor->username.'.';
            } else {
                $subject = '';
                $msg = '';
            }

            $this->messageRepository->add([
                'sender' => null,
                'receiver' => $userId,
                'subject' => $subject,
                'msg' => $msg,
                'added' => now(),
            ]);
        } elseif ($warnLength > 0) {
            $locale = Locale::userLocale($userId);
            if ($warnLength == 255) {
                $userModifyLogs[] = 'Warned by '.$this->actor->username.".\nReason: {$warnPm}.";
                $msg = Locale::trans('user.msg_you_are_warned_by', [], $locale).$this->actor->username.'.'.($warnPm ? Locale::trans('user.msg_reason', [], $locale).$warnPm : '');
                $updateset['warneduntil'] = null;
            } else {
                $warneduntil = date('Y-m-d H:i:s', strtotime(date('Y-m-d H:i:s')) + $warnLength * 604800);
                $dur = $warnLength.Locale::trans('user.msg_week', [], $locale).($warnLength > 1 ? Locale::trans('user.msg_s', [], $locale) : '');
                $msg = Locale::trans('user.msg_you_are_warned_for', [], $locale).$dur.Locale::trans('user.msg_by', [], $locale).$this->actor->username.'.'.($warnPm ? Locale::trans('user.msg_reason', [], $locale).$warnPm : '');
                $userModifyLogs[] = "Warned for {$dur} by ".$this->actor->username.".Reason: {$warnPm}";
                $updateset['warneduntil'] = $warneduntil;
            }

            $subject = Locale::trans('user.msg_you_are_warned', [], $locale);
            $this->messageRepository->add([
                'sender' => null,
                'receiver' => $userId,
                'subject' => $subject,
                'msg' => $msg,
                'added' => now(),
            ]);

            $updateset['warned'] = true;
            $updateset['lastwarned'] = now()->toDateTimeString();
            $updateset['warnedby'] = $currentUserId;
            $updateset['timeswarned'] = new Expression('timeswarned + 1');
        }

        if (in_array($privacy, ['low', 'normal', 'strong'], true)) {
            $updateset['privacy'] = UserPrivacy::fromStringSafe($privacy)->value;
        }

        if ($request->post('resetkey') !== null && $request->post('resetkey') === 'yes') {
            $updateset['passkey'] = $this->passkeyGenerator->generate();
        }

        if ($forumpost !== $curForumpost) {
            $locale = Locale::userLocale($userId);
            if ($forumpost) {
                $userModifyLogs[] = "Posting enabled by {$this->actor->username}";
                $subject = Locale::trans('user.msg_posting_rights_restored', [], $locale);
                $msg = Locale::trans('user.msg_your_posting_rights_restored', [], $locale).$this->actor->username.Locale::trans('user.msg_you_can_post', [], $locale);
            } else {
                $userModifyLogs[] = "Posting disabled by {$this->actor->username}";
                $subject = Locale::trans('user.msg_posting_rights_removed', [], $locale);
                $msg = Locale::trans('user.msg_your_posting_rights_removed', [], $locale).$this->actor->username.Locale::trans('user.msg_probably_reason_two', [], $locale);
            }
            $this->messageRepository->add([
                'sender' => null,
                'receiver' => $userId,
                'subject' => $subject,
                'msg' => $msg,
                'added' => now(),
            ]);
        }

        if ($uploadpos !== $curUploadpos) {
            $locale = Locale::userLocale($userId);
            if ($uploadpos) {
                $userModifyLogs[] = "Upload enabled by {$this->actor->username}";
                $subject = Locale::trans('user.msg_upload_rights_restored', [], $locale);
                $msg = Locale::trans('user.msg_your_upload_rights_restored', [], $locale).$this->actor->username.Locale::trans('user.msg_you_upload_can_upload', [], $locale);
            } else {
                $userModifyLogs[] = "Upload disabled by {$this->actor->username}";
                $subject = Locale::trans('user.msg_upload_rights_removed', [], $locale);
                $msg = Locale::trans('user.msg_your_upload_rights_removed', [], $locale).$this->actor->username.Locale::trans('user.msg_probably_reason_two', [], $locale);
            }
            $this->messageRepository->add([
                'sender' => null,
                'receiver' => $userId,
                'subject' => $subject,
                'msg' => $msg,
                'added' => now(),
            ]);
        }

        if ($downloadpos !== $curDownloadpos) {
            $locale = Locale::userLocale($userId);
            if ($downloadpos) {
                $userModifyLogs[] = "Download enabled by {$this->actor->username}";
                $subject = Locale::trans('user.msg_download_rights_restored', [], $locale);
                $msg = Locale::trans('user.msg_your_download_rights_restored', [], $locale).$this->actor->username.Locale::trans('user.msg_you_can_download', [], $locale);
            } else {
                $userModifyLogs[] = "Download disabled by {$this->actor->username}";
                $subject = Locale::trans('user.msg_download_rights_removed', [], $locale);
                $msg = Locale::trans('user.msg_your_download_rights_removed', [], $locale).$this->actor->username.Locale::trans('user.msg_probably_reason_three', [], $locale);
            }
            $this->messageRepository->add([
                'sender' => null,
                'receiver' => $userId,
                'subject' => $subject,
                'msg' => $msg,
                'added' => now(),
            ]);
        }

        $modcomment = trim((string) ($request->post('modcomment') ?? ''));
        if ($modcomment !== '') {
            $userModifyLogs[] = date('Y-m-d').' - '.$modcomment.' (by '.$this->actor->username.')';
        }

        $oldPasskey = array_key_exists('passkey', $updateset)
            ? User::query()->where('id', $userId)->value('passkey')
            : null;

        $this->modtaskRepository->updateUser($userId, $updateset);

        if (! empty($userModifyLogs)) {
            $insert = [];
            foreach ($userModifyLogs as $log) {
                $insert[] = [
                    'user_id' => $userId,
                    'content' => $log,
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ];
            }
            $this->userDetailRepository->insertUserModifyLogs($insert);
        }

        Cache::clearUser($userId);
        // clearUser() runs after the update and only sees the new passkey —
        // the lookup entries cached under the OLD passkey (announce/scrape/RSS
        // auth, 1 h TTL) must be dropped explicitly or a reset passkey keeps
        // authenticating until they expire.
        if (is_string($oldPasskey) && $oldPasskey !== '') {
            Cache::clearPasskeyLookup($oldPasskey);
        }

        $returnto = (string) $request->post('returnto');
        $prefix = Url::absolute($baseUrl);

        return redirect($prefix.SafeReturnUrl::filter($returnto, '/userdetails?id='.$userId));
    }

    public function modrules(Request $request): View|RedirectResponse|Response
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Only Administrators and above can modify the Rules, sorry.');
        }

        $act = (string) ($request->query('act') ?? 'list');

        if ($act === 'del') {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        if ($act === 'newsect') {
            $langs = Locale::languageList('rule_lang', null);
            $defLang = SiteConfig::current()->main->defaultLang();

            return $this->renderPage($request, 'modrules', true, [
                'vm' => ModrulesPageViewModel::fromPageData([
                    'mode' => 'newsect',
                    'langs' => $langs,
                    'deflang' => $defLang,
                ])]);
        }

        if ($act === 'edit') {
            $id = (int) ($request->query('id') ?? 0);
            $rule = $this->ruleRepository->findById($id) ?? [];
            $langs = Locale::languageList('site_lang', null);

            return $this->renderPage($request, 'modrules', true, [
                'vm' => ModrulesPageViewModel::fromPageData([
                    'mode' => 'edit',
                    'rule' => $rule,
                    'langs' => $langs,
                ])]);
        }

        $rules = array_map(function (array $arr): array {
            $arr['textHtml'] = Format::formatComment(Cast::toStr($arr['text'] ?? null));

            return $arr;
        }, $this->ruleRepository->listAllWithLang());

        return $this->renderPage($request, 'modrules', true, [
            'vm' => ModrulesPageViewModel::fromPageData([
                'mode' => 'list',
                'rows' => $rules,
            ])]);

    }

    private function modtaskPreamble(): ?Response
    {
        $currentUser = $this->actor->toLegacyArray();
        $currentUserId = (int) ($this->actor->id);

        if (! Permission::can(PermissionEnum::MANAGE_USER_BASIC_INFO, $this->userDetailRepository->findOrFailById($currentUserId))) {
            Log::writeWithContext(
                'User '.($this->actor->username)." (id: {$currentUserId}) is hacking user's profile. IP : ".Network::clientIp(),
                'mod'
            );

            return $this->abortResponse('Error', 'Permission denied. For security reason, we logged this action');
        }

        return null;
    }

    public function modrulesSubmit(ModrulesRequest $request): View|RedirectResponse|Response
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Only Administrators and above can modify the Rules, sorry.');
        }

        $act = (string) ($request->query('act') ?? 'list');

        if ($act === 'addsect') {
            $title = (string) $request->post('title');
            $text = (string) $request->post('text');
            $language = (int) $request->post('language');
            $this->ruleRepository->insert([
                'title' => $title,
                'text' => $text,
                'lang_id' => $language,
            ]);
            Cache::forgetWithLocales('rules');

            return redirect('/web/modrules');
        }

        if ($act === 'edited') {
            $id = (int) ($request->post('id') ?? 0);
            $title = (string) $request->post('title');
            $text = (string) $request->post('text');
            $language = (int) $request->post('language');
            $this->ruleRepository->updateById($id, [
                'title' => $title,
                'text' => $text,
                'lang_id' => $language,
            ]);
            Cache::forgetWithLocales('rules');

            return redirect('/web/modrules');
        }

        if ($act === 'del') {
            $id = (int) ($request->post('id') ?? 0);
            $sure = (int) ($request->post('sure') ?? 0);
            if (! $sure) {
                return $this->abortResponse('Delete Rule', 'You are about to delete a rule. Click <a class="altlink" href="/web/modrules?act=edit&id='.$id.'">here</a> to go back. To confirm deletion, use the delete button on the rules page.', false);
            }
            $this->ruleRepository->deleteById($id);
            Cache::forgetWithLocales('rules');

            return redirect('/web/modrules');
        }

        return $this->modrules($request);
    }
}
