<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\SecureTokenServiceInterface;
use App\Enums\UserStatus;
use App\Events\UserUpdated;
use App\Exceptions\AuthenticationException;
use App\Models\User;
use App\Repositories\UserAccountRepository;
use App\Support\AuthCookie;
use App\Support\Cache;
use App\Support\Captcha;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Email;
use App\Support\Mail;
use App\Support\Url;
use Illuminate\Support\Facades\Cache as CacheFacade;

/**
 * Handles account confirmation and confirmation-resend flows.
 */
class EmailConfirmation
{
    private const CONFIRMATION_TOKEN_TABLE = 'email_confirmation_tokens';

    private const RESEND_RATE_LIMIT = 5;

    private const RESEND_RATE_LIMIT_TTL = 3600;

    public function __construct(
        private readonly WebAuthService $authService,
        private readonly SecureTokenServiceInterface $tokenService,
        private readonly UserAccountRepository $userAccountRepository,
    ) {}

    /**
     * Confirm a pending account from a confirmation link.
     */
    public function confirm(int $id, string $confirmToken, string $ip): User
    {
        $user = $this->userAccountRepository->findByIdFields($id, ['id', 'passhash', 'secret', 'auth_key', 'editsecret', 'status', 'username']);

        if (! $user) {
            abort(404);
        }

        if ($user->status === UserStatus::CONFIRMED) {
            return $user;
        }

        if ($user->status !== UserStatus::PENDING) {
            abort(404);
        }

        // W1-05: Verify token via SecureTokenService (atomic consumption)
        $tokenRow = $this->tokenService->consume(self::CONFIRMATION_TOKEN_TABLE, $confirmToken);

        if ($tokenRow === null || Cast::toInt($tokenRow['user_id']) !== $id) {
            abort(404);
        }

        $affected = $this->userAccountRepository->updateByIdAndStatus($id, UserStatus::PENDING->value, [
            'status' => UserStatus::CONFIRMED->value,
            'editsecret' => '',
        ]);

        if (! $affected) {
            abort(404);
        }

        $user->refresh();

        event(new UserUpdated($user));
        Cache::clearUser($id, '');
        AuthCookie::setLoginCookie($id);

        return $user;
    }

    /**
     * Re-send a confirmation email for a pending account.
     *
     * @param  array<string, mixed>  $data
     */
    public function resendConfirmation(array $data, string $ip, string $langFolder): string
    {
        if (SiteConfig::current()->main->verification('email') === 'admin') {
            throw new AuthenticationException(__('confirm_resend.std_need_admin_verification'));
        }

        $this->authService->assertNotBanned($ip);
        $this->verifyCaptcha($data, $ip);

        $email = Email::sanitizeForDisplay(trim(Cast::toStr($data['email'] ?? null)));

        if ($email === '') {
            throw new AuthenticationException(__('confirm_resend.std_fields_blank'));
        }

        if (! Email::isWellFormed($email)) {
            $this->authService->recordFailedAttempt($ip);
            throw new AuthenticationException(__('confirm_resend.std_invalid_email_address'));
        }

        $user = $this->userAccountRepository->findByEmail($email);

        if (! $user) {
            $this->authService->recordFailedAttempt($ip);
            throw new AuthenticationException(__('confirm_resend.std_email_not_found'));
        }

        if ($user->status !== UserStatus::PENDING) {
            $this->authService->recordFailedAttempt($ip);
            throw new AuthenticationException(__('confirm_resend.std_user_already_confirm'));
        }

        // W1-05: Rate-limit resend requests (max 5 per hour per IP)
        $this->assertResendRateLimit($ip);

        // This endpoint must not touch user credentials: a guest POST
        // proves no mailbox ownership, so writing passhash here allowed
        // pre-auth takeover of any pending account.
        // W1-05: Revoke old confirmation tokens and generate a new secure one
        $this->revokeConfirmationTokens($user->id);
        $confirmToken = $this->generateConfirmationToken((int) $user->id, $ip);

        $this->sendConfirmationEmail((string) $user->username, $email, (int) $user->id, $confirmToken, $ip, $langFolder);

        return '/web/ok?type=signup&email='.rawurlencode($email);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function verifyCaptcha(array $data, string $ip): void
    {
        if (! $this->authService->isCaptchaEnabled()) {
            return;
        }

        $payload = [
            'imagehash' => Cast::toStr($data['imagehash'] ?? null),
            'imagestring' => Cast::toStr($data['imagestring'] ?? null),
            'request' => $data,
        ];

        try {
            $verified = Captcha::manager()->driver()->verify($payload, ['ip' => $ip]);
        } catch (\Throwable $exception) {
            $verified = false;
        }

        if (! $verified) {
            $this->authService->recordFailedAttempt($ip);
            throw new AuthenticationException(__('functions.std_invalid_image_code'));
        }
    }

    /**
     * W1-05: Generate a secure confirmation token and store its digest.
     */
    public function generateConfirmationToken(int $userId, string $ip): string
    {
        $token = $this->tokenService->generate();
        $this->tokenService->store(self::CONFIRMATION_TOKEN_TABLE, $token, [
            'user_id' => $userId,
            'ip' => $ip,
        ]);

        return $token;
    }

    /**
     * W1-05: Revoke all existing confirmation tokens for a user.
     */
    private function revokeConfirmationTokens(int $userId): void
    {
        $this->tokenService->revokeUnconsumed(self::CONFIRMATION_TOKEN_TABLE, $userId);
    }

    /**
     * W1-05: Rate-limit resend requests per IP (max 5 per hour).
     */
    private function assertResendRateLimit(string $ip): void
    {
        // add() seeds the TTL atomically; increment() is atomic too — the old
        // get+put pair let concurrent resends slip past the limit.
        $cacheKey = "confirm_resend_rate:{$ip}";
        CacheFacade::add($cacheKey, '0', self::RESEND_RATE_LIMIT_TTL);
        $count = (int) CacheFacade::increment($cacheKey);
        if ($count > self::RESEND_RATE_LIMIT) {
            throw new AuthenticationException(('Too many confirmation email requests. Please try again later.'));
        }
    }

    public function sendConfirmationEmail(
        string $username,
        string $email,
        int $userId,
        string $confirmToken,
        string $ip,
        string $langFolder,
    ): void {
        $baseUrl = Url::siteBase();
        $confirmUrl = $baseUrl.'/confirm?id='.$userId.'&secret='.$confirmToken;
        $resendUrl = $baseUrl.'/confirm_resend';
        $siteName = SiteConfig::current()->basic->siteName();
        $reportEmail = SiteConfig::current()->main->reportEmail('');

        $title = $siteName.(__('confirm_resend.mail_title'));

        $body = view('emails.confirm-resend', [
            'username' => $username,
            'email' => $email,
            'ip' => $ip,
            'confirmUrl' => $confirmUrl,
            'resendUrl' => $resendUrl,
            'siteName' => $siteName,
            'reportEmail' => $reportEmail,
        ])->render();

        Mail::queueLegacy(
            $email,
            $siteName,
            SiteConfig::current()->main->siteEmail(''),
            $title,
            nl2br($body),
            'signup',
            false,
            false,
            '',
            'UTF-8',
        );
    }
}
