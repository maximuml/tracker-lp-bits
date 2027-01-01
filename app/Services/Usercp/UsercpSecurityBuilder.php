<?php

declare(strict_types=1);

namespace App\Services\Usercp;

use App\Contracts\UsercpSecurityBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\UserPrivacy;
use App\Repositories\UserPasskeyRepository;
use App\Support\AssetAppender;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Html\SafeHtml;
use App\Support\TwoFactorAuthHelper;
use App\ViewModels\Usercp\PasskeyItem;
use App\ViewModels\Usercp\TwoStepState;
use App\ViewModels\Usercp\UsercpSecuritySection;

/**
 * Builds the usercp "security" settings section (with optional confirm step).
 */
final class UsercpSecurityBuilder implements UsercpSecurityBuilderInterface
{
    public function __construct(
        private readonly UserPasskeyRepository $passkeyRepository
    ) {}

    public function build(ActorContext $actor, string $type): UsercpSecuritySection
    {
        $showEmailChange = SiteConfig::current()->security->emailChangeAllowed(false)
            && SiteConfig::current()->smtp->type() !== 'none';

        // Two-step auth
        $hasSecret = ! empty($actor->value('two_step_secret'));
        $secret = '';
        $qrCodeUrl = '';
        if (! $hasSecret) {
            // After a failed confirmation the flashed input carries the
            // secret the member already scanned — regenerating it here
            // would silently invalidate their authenticator entry.
            $req = request();
            $secret = $req->hasSession() ? Cast::toStr($req->session()->getOldInput('two_step_secret', '')) : '';
            if ($secret === '') {
                $secret = TwoFactorAuthHelper::createSecret();
            }
            $siteConfig = SiteConfig::current();
            $label = sprintf('%s(%s)', $siteConfig->basic->siteName(), $actor->username);
            $qrCodeUrl = TwoFactorAuthHelper::qrCodeUrl($label, $secret);
        }

        $currentPrivacy = UserPrivacy::tryFrom(Cast::toInt($actor->value('privacy', 1))) ?? UserPrivacy::NORMAL;

        // For the confirm step, capture the posted values to re-render as hidden fields
        $confirmHidden = [];
        $isConfirm = $type === 'save';
        if ($isConfirm) {
            $confirmHidden = [
                'resetpasskey' => (string) (request()->post('resetpasskey') ?? ''),
                'resetauthkey' => (string) (request()->post('resetauthkey') ?? ''),
                'email' => trim((string) request()->post('email')),
                'chpassword' => (string) (request()->post('chpassword') ?? ''),
                'privacy' => (string) (request()->post('privacy') ?? ''),
                'two_step_secret' => (string) (request()->post('two_step_secret') ?? ''),
                'two_step_code' => (string) (request()->post('two_step_code') ?? ''),
            ];
        }

        // Saved message flags
        $savedFlags = [
            'mail' => request()->query('mail') === '1',
            'passkey' => request()->query('passkey') === '1',
            'password' => request()->query('password') === '1',
            'privacy' => request()->query('privacy') === '1',
        ];

        $savedMessage = '';

        if ($isConfirm) {
            AssetAppender::js('js/nx-crypto.js', 'footer', true, 'nx-crypto');
            AssetAppender::js('js/auth-form.js', 'footer', true, 'auth-form');
        } else {
            AssetAppender::js('js/auth-form.js', 'footer', true, 'auth-form');

            $savedMessage = __('usercp.text_settings_saved');
            if ($savedFlags['mail']) {
                $savedMessage .= ' '.(__('usercp.std_confirmation_email_sent'));
            }
            if ($savedFlags['passkey']) {
                $savedMessage .= ' '.(__('usercp.std_passkey_reset'));
            }
            if ($savedFlags['password']) {
                $savedMessage .= ' '.(__('usercp.std_password_changed'));
            }
            if ($savedFlags['privacy']) {
                $savedMessage .= ' '.(__('usercp.std_privacy_level_updated'));
            }
        }

        return new UsercpSecuritySection(
            type: $type,
            isConfirm: $isConfirm,
            confirmHidden: $confirmHidden,
            savedFlags: $savedFlags,
            savedMessage: $savedMessage,
            showEmailChange: $showEmailChange,
            twoStep: new TwoStepState($hasSecret, $secret, $qrCodeUrl),
            privacy: $currentPrivacy->stringValue(),
            email: Cast::toStr($actor->value('email', '')),
            passkeys: $isConfirm ? [] : $this->buildPasskeyItems($actor->id),
            cspNonce: Cast::toStr(request()->attributes->get('csp_nonce', '')),
            confirmHtml: SafeHtml::fromPlainText(''),
        );
    }

    /**
     * Map the user's registered passkeys to view items with resolved
     * authenticator metadata (icon + display name) from the AAGUID list.
     *
     * @return list<PasskeyItem>
     */
    private function buildPasskeyItems(int $userId): array
    {
        AssetAppender::js('js/passkey.js', 'footer', true);

        $passkeys = $this->passkeyRepository->getList($userId);
        $aaguids = $passkeys->isEmpty() ? [] : (array) $this->passkeyRepository->getAaguids();

        $items = [];
        foreach ($passkeys as $passkey) {
            /** @var array{icon_dark?: string, name?: string}|null $meta */
            $meta = $aaguids[$passkey->getAaguidFormatted()] ?? null;
            $items[] = new PasskeyItem(
                credentialId: (string) $passkey->credential_id,
                iconUrl: isset($meta['icon_dark']) ? (string) $meta['icon_dark'] : UserPasskeyRepository::DEFAULT_ICON,
                iconAlt: isset($meta['name']) ? (string) $meta['name'] : (string) $passkey->credential_id,
                displayName: isset($meta['name']) ? (string) $meta['name'] : (string) $passkey->credential_id,
                showCredentialId: $meta !== null,
                createdAt: $passkey->created_at,
            );
        }

        return $items;
    }
}
