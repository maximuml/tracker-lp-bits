<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\CleanupServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Http\Requests\CleanupRequest;
use App\Http\Requests\MailTestRequest;
use App\Support\Config\SiteConfig;
use App\Support\Email;
use App\Support\Mail;
use App\Support\UserDisplay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class SystemMaintenanceController extends BasePageController
{
    public function __construct(
        private readonly ActorContext $actor,
        private readonly CleanupServiceInterface $cleanupService,
    ) {}

    public function cleanup(CleanupRequest $request): Response
    {

        return \response(
            $this->cleanupService->runFull($request->boolean('forceall'), true),
            200,
            ['Content-Type' => 'text/html; charset=utf-8']
        );

    }

    public function mailtestSubmit(MailTestRequest $request): View|RedirectResponse|Response
    {
        return $this->mailtest($request);
    }

    public function mailtest(Request $request): View|RedirectResponse|Response
    {
        if ($this->actor->isGuest()) {
            $qs = $request->getQueryString();

            return redirect('/web/mailtest'.($qs ? '?'.$qs : ''));
        }

        if (UserDisplay::currentClass() < UC_SYSOP) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        if ($request->post('action') === 'sendmail') {
            $email = Email::sanitizeForDisplay((string) trim((string) $request->post('email', '')));
            if (! Email::isWellFormed($email)) {
                return $this->abortResponse(
                    (string) (__('mailtest.std_error')),
                    (string) (__('mailtest.std_invalid_email_address')),
                );
            }

            $smtpType = SiteConfig::current()->smtp->type('');
            if ($smtpType === '' || $smtpType === 'none') {
                return $this->abortResponse(
                    (string) (__('functions.std_error')),
                    (string) (__('functions.text_unable_to_send_mail')).' (SMTP disabled)',
                    false,
                );
            }

            $siteName = SiteConfig::current()->basic->siteName();
            $siteEmail = SiteConfig::current()->main->siteEmail();
            $title = $siteName.(__('mailtest.text_smtp_testing_mail'));
            $body = (string) (__('mailtest.mail_test_mail_content'));
            $sendResult = Mail::queueLegacy($email, $siteName, $siteEmail, $title, $body, 'mailtest', false, false, '', 'UTF-8');

            if ($sendResult === true) {
                return $this->abortResponse(
                    (string) (__('mailtest.std_success')),
                    (string) (__('mailtest.std_success_note')),
                );
            }

            return $this->abortResponse(
                (string) (__('functions.std_error')),
                (string) (__('functions.text_unable_to_send_mail')).' (SMTP disabled or mail not sent)',
                false,
            );
        }

        return $this->renderPage($request, 'mailtest', true, [
        ]);
    }

    public function cron(Request $request): Response
    {

        return \response(
            $this->cleanupService->triggerCron(),
            200,
            ['Content-Type' => 'text/plain; charset=utf-8']
        );

    }
}
