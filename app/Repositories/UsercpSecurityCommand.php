<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\SecureTokenServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\DTOs\Usercp\SecuritySettingsDto;
use App\Enums\UserPrivacy;
use App\Models\User;
use App\Services\WebAuthService;
use App\Support\AuthCookie;
use App\Support\Cache;
use App\Support\Config\SiteConfig;
use App\Support\Mail;
use App\Support\PasswordHasher;
use App\Support\Security\PasskeyGenerator;
use App\Support\Token;
use App\Support\TwoFactorAuthHelper;
use App\Support\Url;
use App\Support\UserPartitionSync;
use App\Support\Validators;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache as CacheFacade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Security-related user control panel commands.
 */
final class UsercpSecurityCommand
{
    public function __construct(
        private readonly PasskeyGenerator $passkeyGenerator,
        private readonly SecureTokenServiceInterface $secureTokenService,
        private readonly TorrentDownloadRepository $torrentDownloadRepository,
        private readonly WebAuthService $webAuthService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateUser(int $userId, array $data): bool
    {
        $updated = (bool) User::query()->where('id', $userId)->update($data);
        // Builder updates bypass the partition observer.
        UserPartitionSync::sync($userId, $data);

        return $updated;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateSecurity(int $userId, array $data, bool $resetAuthKey): bool
    {
        $revokeSessions = array_key_exists('passhash', $data) || array_key_exists('auth_key', $data);
        $passkeyChanged = array_key_exists('passkey', $data);
        $oldPasskey = $passkeyChanged
            ? User::query()->where('id', $userId)->value('passkey')
            : null;
        $updated = (bool) DB::transaction(function () use ($userId, $data, $resetAuthKey, $revokeSessions) {
            if ($revokeSessions) {
                $data['auth_version'] = DB::raw('auth_version + 1');
            }
            if ($data !== []) {
                User::query()->where('id', $userId)->update($data);
                // Builder updates bypass the partition observer.
                UserPartitionSync::sync($userId, $data);
            }
            if ($revokeSessions) {
                User::query()->findOrFail($userId)->tokens()->delete();
            }
            if ($resetAuthKey) {
                $this->torrentDownloadRepository->resetTrackerReportAuthKeySecret($userId);
            }

            return true;
        });

        if ($revokeSessions || $passkeyChanged) {
            Cache::clearUser($userId, '');
        }
        if (is_string($oldPasskey) && $oldPasskey !== '') {
            // The passkey lookup cache (announce/scrape/RSS auth) is keyed by
            // the passkey hash with a 1 h TTL, and clearUser() above only sees
            // the NEW passkey — the row is already updated. Without this, a
            // reset (potentially leaked) passkey keeps authenticating until
            // the cached entry expires.
            Cache::clearPasskeyLookup($oldPasskey);
        }

        return $updated;
    }

    /**
     * Process the legacy usercp security "confirm" form and return the redirect URL.
     */
    public function updateSecurityFromLegacyRequest(Request $request): string
    {
        $actorUser = ActorContext::current()->user;
        if (! $actorUser instanceof User) {
            throw new \RuntimeException('Unauthenticated');
        }
        // The actor snapshot is hydrated from the legacy array, which hides
        // credential columns — reload the row so passhash/secret checks see
        // real values.
        $user = User::query()->findOrFail($actorUser->id);

        $responseRaw = $request->input('response', '');
        $response = is_scalar($responseRaw) ? (string) $responseRaw : '';
        $oldPasswordRaw = $request->input('oldpassword', '');
        $oldPassword = is_scalar($oldPasswordRaw) ? (string) $oldPasswordRaw : '';
        if ($response === '' && $oldPassword === '') {
            throw ValidationException::withMessages(['oldpassword' => (string) __('usercp.std_enter_old_password')])->redirectTo('/usercp?action=security');
        }

        // For argon2id users, verify via plaintext password (sent over HTTPS)
        $userAlgo = (string) ($user->passhash_algo ?? PasswordHasher::ALGO_SHA256);
        if ($oldPassword !== '' && $userAlgo === PasswordHasher::ALGO_ARGON2ID) {
            if (! password_verify($oldPassword, (string) $user->passhash)) {
                throw ValidationException::withMessages(['oldpassword' => (string) __('usercp.std_wrong_password_note')])->redirectTo('/usercp?action=security');
            }
        } else {
            $challenge = $this->getChallenge((string) $user->username);
            if (empty($challenge)) {
                throw ValidationException::withMessages(['oldpassword' => 'expired!'])->redirectTo('/usercp?action=security');
            }

            $expectedResponse = hash_hmac('sha256', (string) $user->passhash, (string) $challenge);
            if (! hash_equals($expectedResponse, $response)) {
                throw ValidationException::withMessages(['oldpassword' => (string) __('usercp.std_wrong_password_note')])->redirectTo('/usercp?action=security');
            }
        }

        $data = [];
        $changedemail = 0;
        $passupdated = 0;
        $privacyupdated = 0;
        $resetpasskey = $request->input('resetpasskey') == 1 ? 1 : 0;
        $resetAuthKey = $request->input('resetauthkey') == 1;

        $emailRaw = $request->input('email', '');
        $email = is_scalar($emailRaw) ? trim((string) $emailRaw) : '';
        $chpasswordRaw = $request->input('chpassword', '');
        $chpassword = is_scalar($chpasswordRaw) ? (string) $chpasswordRaw : '';
        $privacyRaw = $request->input('privacy', '');
        $privacy = is_scalar($privacyRaw) ? (string) $privacyRaw : '';

        $twoStepSecretRaw = $request->input('two_step_secret') ?? '';
        $twoStepSecret = is_scalar($twoStepSecretRaw) ? (string) $twoStepSecretRaw : '';
        $twoStepSecretHashRaw = $request->input('two_step_code') ?? '';
        $twoStepSecretHash = is_scalar($twoStepSecretHashRaw) ? (string) $twoStepSecretHashRaw : '';

        if ($twoStepSecretHash !== '') {
            if (empty($user->two_step_secret)) {
                $secretToVerify = $twoStepSecret;
                $data['two_step_secret'] = $twoStepSecret;
            } else {
                $secretToVerify = $user->two_step_secret;
                $data['two_step_secret'] = '';
            }

            if (! TwoFactorAuthHelper::verifyCode($secretToVerify, $twoStepSecretHash)) {
                throw ValidationException::withMessages(['twostepcode' => 'Invalid two step code'])->redirectTo('/usercp?action=security');
            }
        }

        if ($chpassword !== '') {
            $passhash = PasswordHasher::hash($chpassword);
            $data['passhash'] = $passhash;
            $data['passhash_algo'] = PasswordHasher::ALGO_ARGON2ID;
            $data['must_change_password'] = 0;
            $data['auth_key'] = Token::randomHex(20);
            $passupdated = 1;
        }

        $config = SiteConfig::current();
        $emailChangeAllowed = $config->security->emailChangeAllowed(false);
        $smtpType = $config->smtp->type('none');

        if ($emailChangeAllowed && $smtpType !== 'none' && $email !== '' && $email !== $user->email) {
            if (! Validators::isEmail($email)) {
                throw ValidationException::withMessages(['email' => (string) __('usercp.std_wrong_email_address_format')])->redirectTo('/usercp?action=security');
            }

            if ($this->emailExistsForOther($email, (int) $user->id)) {
                throw ValidationException::withMessages(['email' => (string) __('usercp.std_email_in_use')])->redirectTo('/usercp?action=security');
            }

            $changedemail = 1;
        }

        if ($resetpasskey === 1) {
            $data['passkey'] = $this->passkeyGenerator->generate();
        }

        $siteName = $config->basic->siteName();
        $siteEmail = $config->main->siteEmail();
        $baseUrl = Url::absolute($config->basic->baseUrl());

        if ($changedemail === 1) {
            $hash = $this->secureTokenService->generate();
            $obemail = rawurlencode($email);
            $data['editsecret'] = $this->secureTokenService->emailChangeDigest($hash, $email);

            $subject = $siteName.(__('usercp.mail_profile_change_confirmation'));
            $body = view('emails.profile-change-confirm', [
                'username' => $user->username,
                'email' => $email,
                'ip' => $request->ip(),
                'confirmUrl' => $baseUrl.'/web/confirmemail/'.$user->id.'/'.$hash.'/'.$obemail,
                'siteName' => $siteName,
            ])->render();

            Mail::queueLegacy($email, $siteName, $siteEmail, $subject, nl2br($body), 'profile change', false, false, '', 'UTF-8');
        }

        if (! in_array($privacy, ['normal', 'low', 'strong'], true)) {
            $privacy = 'normal';
        }

        $data['privacy'] = UserPrivacy::fromStringSafe($privacy)->value;
        if ($user->privacy !== UserPrivacy::fromStringSafe($privacy)) {
            $privacyupdated = 1;
        }

        $this->updateSecurity((int) $user->id, $data, $resetAuthKey);
        if ($passupdated === 1) {
            AuthCookie::setLoginCookie((int) $user->id, null, 0);
        }

        $to = '/usercp?action=security&type=saved';
        if ($changedemail === 1) {
            $to .= '&mail=1';
        }
        if ($resetpasskey === 1) {
            $to .= '&passkey=1';
        }
        if ($passupdated === 1) {
            $to .= '&password=1';
        }
        if ($privacyupdated === 1) {
            $to .= '&privacy=1';
        }

        Cache::clearUser($user->id, '');
        $this->deleteChallenge((string) $user->username);

        return $to;
    }

    /**
     * Update security settings for the authenticated user via API.
     *
     * @return array<string, mixed>
     */
    public function updateSecurityApi(SecuritySettingsDto $dto): array
    {
        $actorUser = ActorContext::current()->user;
        if (! $actorUser instanceof User) {
            throw new \RuntimeException('Unauthenticated');
        }
        // See updateSecurityFromLegacyRequest — credential columns need a
        // fresh row, not the hidden-field-trimmed actor snapshot.
        $user = User::query()->findOrFail($actorUser->id);

        if (! $this->webAuthService->validatePassword($user, $dto->currentPassword)) {
            throw ValidationException::withMessages(['current_password' => ['Wrong password.']]);
        }

        $data = [];
        $changedemail = 0;
        $resetpasskey = $dto->resetpasskey;
        $resetAuthKey = $dto->resetauthkey;

        if ($dto->newPassword !== null && $dto->newPassword !== '') {
            $data['passhash'] = PasswordHasher::hash($dto->newPassword);
            $data['passhash_algo'] = PasswordHasher::ALGO_ARGON2ID;
            $data['must_change_password'] = 0;
            $data['auth_key'] = Token::randomHex(20);
        }

        $email = (string) ($dto->email ?? '');
        $config = SiteConfig::current();
        $emailChangeAllowed = $config->security->emailChangeAllowed(false);
        $smtpType = $config->smtp->type('none');
        $siteName = $config->basic->siteName();
        $siteEmail = $config->main->siteEmail();
        $baseUrl = Url::absolute($config->basic->baseUrl());

        if ($emailChangeAllowed && $smtpType !== 'none' && $email !== '' && $email !== $user->email) {
            if (! Validators::isEmail($email)) {
                throw ValidationException::withMessages(['email' => [__('usercp.std_wrong_email_address_format')]]);
            }

            if ($this->emailExistsForOther($email, (int) $user->id)) {
                throw ValidationException::withMessages(['email' => [__('usercp.std_email_in_use')]]);
            }

            $hash = $this->secureTokenService->generate();
            $obemail = rawurlencode($email);
            $data['editsecret'] = $this->secureTokenService->emailChangeDigest($hash, $email);
            $changedemail = 1;

            $subject = $siteName.(__('usercp.mail_profile_change_confirmation'));
            $body = view('emails.profile-change-confirm', [
                'username' => $user->username,
                'email' => $email,
                'ip' => $dto->ip,
                'confirmUrl' => $baseUrl.'/web/confirmemail/'.$user->id.'/'.$hash.'/'.$obemail,
                'siteName' => $siteName,
            ])->render();

            Mail::queueLegacy($email, $siteName, $siteEmail, $subject, nl2br($body), 'profile change', false, false, '', 'UTF-8');
        }

        if ($resetpasskey) {
            $data['passkey'] = $this->passkeyGenerator->generate();
        }

        if ($dto->twoStepCode !== null && $dto->twoStepCode !== '') {
            $secretToVerify = empty($user->two_step_secret) ? ($dto->twoStepSecret ?? '') : $user->two_step_secret;
            if ($secretToVerify === '' || ! TwoFactorAuthHelper::verifyCode($secretToVerify, $dto->twoStepCode)) {
                throw ValidationException::withMessages(['two_step_code' => ['Invalid two step code']]);
            }

            $data['two_step_secret'] = empty($user->two_step_secret) ? $secretToVerify : '';
        }

        if ($dto->privacy !== null && $dto->privacy !== '') {
            $data['privacy'] = UserPrivacy::fromStringSafe($dto->privacy)->value;
        }

        // Audit5 N15: a bare resetauthkey request carries no other field —
        // gating on $data skipped the reset entirely.
        if ($data !== [] || $resetAuthKey) {
            $this->updateSecurity((int) $user->id, $data, $resetAuthKey);
            Cache::clearUser($user->id, '');
        }

        return User::query()->find($user->id)?->toApiArray() ?? [];
    }

    public function getChallenge(string $username): ?string
    {
        $challenge = CacheFacade::get(Token::challengeKey($username));

        return is_scalar($challenge) ? (string) $challenge : null;
    }

    public function deleteChallenge(string $username): bool
    {
        Cache::forgetWithLocales(Token::challengeKey($username));

        return true;
    }

    public function emailExistsForOther(string $email, int $userId): bool
    {
        return User::query()->where('email', $email)->where('id', '!=', $userId)->exists();
    }

    /**
     * Apply the verified email change only while the expected editsecret still matches.
     */
    public function applyEmailChange(int $userId, string $expectedSecret, string $email): int
    {
        return User::query()
            ->where('id', $userId)
            ->where('editsecret', $expectedSecret)
            ->update(['editsecret' => '', 'email' => $email]);
    }
}
