<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Http\Requests\ContactstaffSubmitRequest;
use App\Http\Requests\SendContactStaffRequest;
use App\Http\Requests\SendStaffMessageRequest;
use App\Http\Requests\StaffmessSubmitRequest;
use App\Jobs\BulkUserMessageJob;
use App\Models\User;
use App\Repositories\StaffMessageRepository;
use App\Support\Cache;
use App\Support\Cast;
use App\Support\Html\SafeHtml;
use App\Support\Http\SafeReturnUrl;
use App\Support\RequestValues;
use App\Support\UserDisplay;
use App\Support\Validators;
use App\ViewModels\StaffmessPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

class StaffMessageController extends BasePageController
{
    public function __construct(private readonly StaffMessageRepository $staffMessageRepository, private readonly UserRepositoryInterface $userRepository,
        private readonly ActorContext $actor,
    ) {}

    public function staffmess(Request $request): View|RedirectResponse|Response
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Sorry', 'Access denied.');
        }

        $currentUser = $this->actor->toLegacyArray();
        $classes = array_chunk(User::classes(), 4, true);
        $returntoQuery = $request->query('returnto');
        $httpReferer = RequestValues::serverValue('HTTP_REFERER');

        return $this->renderPage($request, 'staffmess', true, [
            'vm' => StaffmessPageViewModel::fromPageData([
                'classes' => $classes,
                'body' => SafeHtml::fromPlainText((string) $request->query('body')),
                'receiver' => (int) ($request->query('receiver') ?? 0),
                'username' => SafeHtml::fromPlainText((string) ($this->actor->username)),
                'sent' => (int) ($request->query('sent') ?? 0),
                'showReturnto' => (bool) ($returntoQuery || $httpReferer),
                'returnto' => htmlspecialchars((string) ($returntoQuery ?? $httpReferer)),
            ]),
            // chrome-level flag read by SiteChromeComposer from top-level view data
            'stdheadMsgalert' => false,
        ]);
    }

    public function staffmessSubmit(StaffmessSubmitRequest $request): View|RedirectResponse|Response
    {
        return $this->staffmess($request);
    }

    public function sendStaffMessage(SendStaffMessageRequest $request): Response|RedirectResponse
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $currentUser = $this->actor->toLegacyArray();
        $senderId = $request->post('sender') === 'system' ? null : (int) ($this->actor->id);
        $subject = trim((string) $request->post('subject'));
        $msg = trim((string) $request->post('msg'));

        if ($msg === '') {
            return $this->abortResponse('Error', "Don't leave any fields blank.");
        }

        $selectedClasses = (array) $request->post('classes');
        if (empty($selectedClasses)) {
            return $this->abortResponse('Error', 'No valid filter');
        }
        foreach ($selectedClasses as $class) {
            $classId = Cast::toInt($class);
            if (! Validators::isId($classId) && $classId !== 0) {
                return $this->abortResponse('Error', 'Invalid Class');
            }
        }

        $classIds = array_values(array_map(static fn ($v): int => Cast::toInt($v), $selectedClasses));

        $dryRun = (bool) $request->post('dry_run', false);
        $idempotencyKey = (string) $request->post('idempotency_key', Str::uuid()->toString());

        BulkUserMessageJob::dispatch(
            classIds: $classIds,
            senderId: $senderId,
            subject: $subject,
            body: $msg,
            actorId: $senderId,
            idempotencyKey: $idempotencyKey,
            dryRun: $dryRun,
        );

        return redirect('/web/staffmess?sent=1');
    }

    public function contactstaff(Request $request): View|RedirectResponse|Response
    {
        return $this->renderPage($request, 'contactstaff', true, [
        ]);

    }

    public function contactstaffSubmit(ContactstaffSubmitRequest $request): View|RedirectResponse|Response
    {
        return $this->contactstaff($request);
    }

    public function sendContactStaff(SendContactStaffRequest $request): View|RedirectResponse|Response
    {
        $actor = $this->actor->toLegacyArray();

        $msg = trim((string) $request->post('body'));
        $subject = trim((string) $request->post('subject'));

        if ($msg === '') {
            return $this->abortResponse(__('takecontact.std_error'), __('takecontact.std_please_enter_something'));
        }
        if ($subject === '') {
            return $this->abortResponse(__('takecontact.std_error'), __('takecontact.std_please_define_subject'));
        }

        $currentUserId = (int) ($this->actor->id);
        $moderatorClass = defined('UC_MODERATOR') ? \constant('UC_MODERATOR') : 0;
        $timeNow = defined('TIMENOW') ? (int) constant('TIMENOW') : time();

        if (UserDisplay::currentClass() < $moderatorClass) {
            $last = $this->actor->value('last_staffmsg', null);
            if ($last !== null && strtotime(Cast::toStr($last)) > ($timeNow - 60)) {
                $secs = 60 - ($timeNow - strtotime(Cast::toStr($last)));

                return $this->abortResponse(
                    __('takecontact.std_error'),
                    (__('takecontact.std_message_flooding')).$secs.(__('takecontact.std_second')).($secs == 1 ? '' : (__('takecontact.std_s'))).(__('takecontact.std_before_sending_pm'))
                );
            }
        }

        $this->staffMessageRepository->add($currentUserId, $subject, $msg);

        $this->userRepository->updateFields($currentUserId, ['last_staffmsg' => date('Y-m-d H:i:s')]);
        Cache::clearStaffMessage();

        $returnto = (string) $request->post('returnto');
        if ($returnto !== '') {
            return redirect(SafeReturnUrl::filter($returnto));
        }

        return $this->renderPage($request, 'takecontact', true, [
        ]);
    }
}
