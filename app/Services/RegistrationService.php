<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserClass as UserClassEnum;
use App\Enums\UserGender;
use App\Enums\UserStatus;
use App\Events\UserCreated;
use App\Exceptions\AuthenticationException;
use App\Models\Invite;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Repositories\MessageRepository;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Email;
use App\Support\Locale;
use App\Support\Network;
use App\Support\Token;
use App\Support\Validators;
use Illuminate\Support\Facades\DB;

/**
 * Orchestrates the user registration flow.
 */
class RegistrationService
{
    private const MAX_USERNAME_LENGTH = 12;

    public function __construct(
        private RegistrationRepositories $repositories,
        private WebAuthService $authService,
        private EmailConfirmation $emailConfirmation,
        private InviteValidator $inviteValidator,
        private PasswordSetup $passwordSetup,
        private OutboxService $outboxService,
        private readonly MessageRepository $messageRepository,
    ) {}

    /**
     * Throw when registration is globally disabled, invite-only mismatch,
     * the IP is banned, max users reached, or max accounts per IP reached.
     */
    public function assertCanRegister(string $type, string $ip): void
    {
        try {
            $this->authService->assertNotBanned($ip);
        } catch (AuthenticationException $exception) {
            throw new AuthenticationException(__('functions.std_your_ip_banned'));
        }

        $isInvite = $type === 'invite';
        $isNormal = $type === 'normal';

        if ($isInvite && ! SiteConfig::current()->main->inviteSystem()) {
            throw new AuthenticationException(__('functions.std_invite_system_disabled'));
        }

        if ($isNormal && ! SiteConfig::current()->main->registration()) {
            throw new AuthenticationException(__('functions.std_open_registration_disabled'));
        }

        $maxUsers = (int) SiteConfig::current()->main->maxUsers(0);
        if ($maxUsers > 0 && $this->repositories->userAccount->countUsers() >= $maxUsers) {
            throw new AuthenticationException(__('functions.std_account_limit_reached'));
        }

        $maxIp = (int) SiteConfig::current()->security->maxIp(0);
        if ($maxIp > 0 && $this->repositories->userAccount->countByIp($ip) >= $maxIp) {
            throw new AuthenticationException(
                __('functions.std_the_ip')
                .htmlspecialchars($ip)
                .__('functions.std_used_many_times')
                .htmlspecialchars(SiteConfig::current()->basic->siteName())
                .'.'
            );
        }
    }

    /**
     * Register a new user. Returns the created user and the success redirect URL.
     *
     * @param  array<string, mixed>  $data
     * @return array{user: User, redirect: string}
     */
    public function signup(array $data, string $ip, string $langFolder): array
    {
        $type = ($data['type'] ?? '') === 'invite' ? 'invite' : 'normal';
        $this->assertCanRegister($type, $ip);

        $this->emailConfirmation->verifyCaptcha($data, $ip);

        $isInvite = $type === 'invite';
        $code = $isInvite ? trim(Cast::toStr($data['hash'] ?? null)) : '';
        $inviter = $isInvite ? Cast::toInt($data['inviter'] ?? null) : 0;
        $invite = $isInvite ? $this->inviteValidator->validate($code, $inviter, $langFolder) : null;

        $isPreRegister = SiteConfig::current()->system->isInvitePreEmailAndUsername();

        if ($isInvite && $isPreRegister && ! empty($invite->pre_register_username) && ! empty($invite->pre_register_email)) {
            $username = Cast::toStr($invite->pre_register_username);
            $email = Cast::toStr($invite->pre_register_email);
            $passwordInput = trim(Cast::toStr($data['wantpassword'] ?? null));
        } else {
            $username = trim(Cast::toStr($data['wantusername'] ?? null));
            $email = trim(Cast::toStr($data['email'] ?? null));
            $passwordInput = trim(Cast::toStr($data['wantpassword'] ?? null));
        }

        $email = Email::sanitizeForDisplay($email);
        $country = Cast::toInt($data['country'] ?? null);
        $gender = ucfirst(strtolower(trim(Cast::toStr($data['gender'] ?? null))));
        $passwordAgain = trim(Cast::toStr($data['passagain'] ?? null));

        $this->validateSignupFields(
            $username,
            $email,
            $passwordInput,
            $passwordAgain,
            $gender,
            $country,
            $isInvite && $isPreRegister && $invite !== null,
        );

        $rulesVerify = ($data['rulesverify'] ?? '') === 'yes';
        $faqVerify = ($data['faqverify'] ?? '') === 'yes';
        $ageVerify = ($data['ageverify'] ?? '') === 'yes';
        if (! $rulesVerify || ! $faqVerify || ! $ageVerify) {
            throw new AuthenticationException(__('takesignup.std_unqualified'));
        }

        if ($this->repositories->userAccount->existsByUsername($username)) {
            throw new AuthenticationException(__('takesignup.std_username_exists'));
        }

        if ($this->repositories->userAccount->existsByEmail($email)) {
            throw new AuthenticationException(
                __('takesignup.std_email_address')
                .$email
                .__('takesignup.std_in_use')
            );
        }

        $passwordData = $this->passwordSetup->forNewUser($passwordInput);
        $authKey = Token::randomHex();
        $verification = (string) SiteConfig::current()->main->verification('email');

        $userData = [
            'username' => $username,
            'passhash' => $passwordData['passhash'],
            'passhash_algo' => $passwordData['passhash_algo'],
            'passkey' => $passwordData['passkey'],
            'secret' => $passwordData['secret'],
            'auth_key' => $authKey,
            'editsecret' => $verification === 'admin' ? '' : $passwordData['secret'],
            'email' => $email,
            'country' => $country,
            'gender' => UserGender::fromStringSafe($gender)->value,
            'status' => UserStatus::PENDING->value,
            'class' => SiteConfig::current()->authority->defaultClass((int) UserClassEnum::USER->value),
            'invites' => (int) SiteConfig::current()->main->inviteCount(0),
            'added' => now()->toDateTimeString(),
            'last_access' => now()->toDateTimeString(),
            'lang' => Locale::idFromFolder($langFolder),
            'stylesheet' => (int) SiteConfig::current()->main->defStylesheet(1),
            'uploaded' => max(0, (int) SiteConfig::current()->main->iniUpload(0)),
            'ip' => $ip,
        ];

        if ($isInvite && $invite !== null) {
            $userData['invited_by'] = (int) $invite->inviter;
        }

        $confirmToken = '';
        $user = DB::transaction(function () use ($userData, $isInvite, $invite, $email, $username, $ip, &$confirmToken) {
            // The pre-transaction uniqueness/cap checks are advisory —
            // concurrent signups race past them. Re-checking inside the
            // transaction does not close the TOCTOU on its own (reads are
            // not locking), but combined with the unique indexes it turns
            // the race outcome into a controlled error instead of a raw
            // SQL exception.
            if ($this->repositories->userAccount->existsByUsername($username)) {
                throw new AuthenticationException(__('takesignup.std_username_exists'));
            }
            if ($this->repositories->userAccount->existsByEmail($email)) {
                throw new AuthenticationException(
                    __('takesignup.std_email_address')
                    .$email
                    .__('takesignup.std_in_use')
                );
            }
            $user = $this->repositories->userAccount->createUser($userData);
            $user->makeVisible(['secret']);

            event(new UserCreated($user));

            // T-24: Record user registered event in outbox
            $this->outboxService->recordUserRegistered(
                userId: (int) $user->id,
                userData: [
                    'username' => $user->username,
                    'email' => $user->email,
                    'class' => $user->class,
                    'invited_by' => $isInvite && $invite !== null ? (int) $invite->inviter : null,
                ],
            );

            $this->sendWelcomeMessage($user);
            $this->maybeAddTemporaryInvite((int) $user->id);

            if ($isInvite && $invite !== null) {
                $this->inviteValidator->consume($invite, (int) $user->id, $email, $username);
            }

            // W1-05: Generate a secure confirmation token (CSPRNG + SHA-256 digest)
            $confirmToken = $this->emailConfirmation->generateConfirmationToken((int) $user->id, $ip);

            return $user;
        });

        $redirect = $this->resolveSignupRedirect((int) $user->id, $confirmToken, $user, $verification, $email, $langFolder);

        return ['user' => $user, 'redirect' => $redirect];
    }

    /**
     * Confirm a pending account from a confirmation link.
     */
    public function confirm(int $id, string $confirmToken, string $ip): User
    {
        return $this->emailConfirmation->confirm($id, $confirmToken, $ip);
    }

    /**
     * Re-send a confirmation email for a pending account.
     *
     * @param  array<string, mixed>  $data
     */
    public function resendConfirmation(array $data, string $ip, string $langFolder): string
    {
        return $this->emailConfirmation->resendConfirmation($data, $ip, $langFolder);
    }

    private function sendWelcomeMessage(User $user): void
    {
        $subject = __('takesignup.msg_subject').SiteConfig::current()->basic->siteName().'!';
        $msg = MessageTemplate::forRegisterWelcome($user->lang, ['username' => $user->username]);

        if (empty($msg)) {
            $msg = __('takesignup.msg_congratulations')
                .$user->username
                .sprintf(__('takesignup.msg_you_are_a_member'), SiteConfig::current()->basic->siteName(), SiteConfig::current()->basic->siteName());
        }

        $this->messageRepository->add([
            'sender' => null,
            'receiver' => $user->id,
            'subject' => $subject,
            'added' => now()->toDateTimeString(),
            'msg' => $msg,
        ]);
    }

    private function maybeAddTemporaryInvite(int $userId): void
    {
        $tmpInviteCount = (int) SiteConfig::current()->main->tmpInviteCount(0);
        if ($tmpInviteCount <= 0) {
            return;
        }

        $this->repositories->userModeration->addTemporaryInvite(null, $userId, 'increment', $tmpInviteCount, 7);
    }

    private function resolveSignupRedirect(int $userId, string $confirmToken, User $user, string $verification, string $email, string $langFolder): string
    {
        $type = $user->invited_by ? 'invite' : 'normal';

        if ($verification === 'admin') {
            return $type === 'invite'
                ? '/web/ok?type=inviter'
                : '/web/ok?type=adminactivate';
        }

        if ($verification === 'automatic' || SiteConfig::current()->smtp->type('none') === 'none') {
            return '/confirm?id='.$userId.'&secret='.$confirmToken;
        }

        $this->emailConfirmation->sendConfirmationEmail((string) $user->username, $email, $userId, $confirmToken, Network::clientIp(), $langFolder);

        return '/web/ok?type=signup&email='.rawurlencode($email);
    }

    private function validateSignupFields(
        string $username,
        string $email,
        string $password,
        string $passAgain,
        string $gender,
        int $country,
        bool $preRegistered,
    ): void {
        if (! $preRegistered && ($username === '' || $password === '' || $email === '' || $country === 0 || $gender === '')) {
            throw new AuthenticationException(__('takesignup.std_blank_field'));
        }

        if (strlen($username) > self::MAX_USERNAME_LENGTH) {
            throw new AuthenticationException(__('takesignup.std_username_too_long'));
        }

        if (! $preRegistered && ! Validators::isUsername($username)) {
            throw new AuthenticationException(__('takesignup.std_invalid_username'));
        }

        if (! Email::isWellFormed($email)) {
            throw new AuthenticationException(__('takesignup.std_wrong_email_address_format'));
        }

        $this->passwordSetup->validate($password, $passAgain, $username, 'takesignup');

        $allowedGenders = [UserGender::MALE->stringValue(), UserGender::FEMALE->stringValue()];
        if (! in_array($gender, $allowedGenders, true)) {
            throw new AuthenticationException(__('takesignup.std_invalid_gender'));
        }

        if (! $this->repositories->usercpLookup->countryExists((int) $country)) {
            throw new AuthenticationException(__('takesignup.std_invalid_gender'));
        }
    }
}
