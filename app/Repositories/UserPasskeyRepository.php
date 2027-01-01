<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Passkey;
use App\Support\AuthCookie;
use App\Support\Cache as AppCache;
use App\Support\Config\SiteConfig;
use App\Support\Locale;
use App\Support\Network;
use App\Support\RequestContext;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;
use RuntimeException;

class UserPasskeyRepository extends BaseRepository
{
    private static function toStr(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Dangling FK is invisible to relation type inference — larastan assumes
     * referential integrity, but the users row may be gone — hence the
     * mixed-param indirection.
     */
    private static function modelMissing(mixed $model): bool
    {
        return $model === null;
    }

    public function __construct(
        private readonly RequestContext $requestContext,
        private readonly UserRepository $userRepository,
    ) {}

    public function createWebAuthn(): WebAuthn
    {
        $formats = ['android-key', 'android-safetynet', 'apple', 'fido-u2f', 'packed', 'tpm', 'none'];
        $rpId = explode(':', $this->requestContext->getRequestHost())[0];

        return new WebAuthn(SiteConfig::current()->basic->siteName(), $rpId, $formats);
    }

    /** @param  mixed  $challenge */
    private function putChallenge($challenge): string
    {
        $challengeId = bin2hex(random_bytes(32));
        Cache::put("passkey_challenge_{$challengeId}", $challenge, 120);

        return $challengeId;
    }

    /**
     * @param  mixed  $challengeId
     */
    private function getChallenge($challengeId): ByteBuffer
    {
        $challengeId = self::toStr($challengeId);
        /** @var ByteBuffer|null $challenge */
        $challenge = Cache::get("passkey_challenge_{$challengeId}") ?? null;
        if ($challenge == null) {
            throw new RuntimeException(Locale::trans('passkey.passkey_timeout', [], null));
        }
        AppCache::forgetWithLocales("passkey_challenge_{$challengeId}");

        return $challenge;
    }

    /**
     * @param  mixed  $userId
     * @param  mixed  $userName
     * @return array<int|string, mixed>
     */
    public function getCreateArgs($userId, $userName)
    {
        $WebAuthn = $this->createWebAuthn();

        $passkey = Passkey::query()->where('user_id', '=', $userId)->get();

        $credentialIds = $passkey->pluck('credential_id')->map(fn (mixed $id) => hex2bin(self::toStr($id)))->all();

        // ActorContext supplies an int id; processGet() validates the
        // assertion userHandle against bin2hex((string) user_id), so the
        // registration handle must use the same decimal-string hex form.
        $userNameStr = self::toStr($userName);
        $createArgs = $WebAuthn->getCreateArgs(bin2hex(self::toStr($userId)), $userNameStr, $userNameStr, 120, true, 'preferred', null, $credentialIds);
        $challengeId = $this->putChallenge($WebAuthn->getChallenge());

        return [
            'challengeId' => $challengeId,
            'options' => $createArgs,
        ];
    }

    /**
     * @param  mixed  $userId
     * @param  mixed  $challengeId
     * @param  mixed  $clientDataJSON
     * @param  mixed  $attestationObject
     * @return mixed
     */
    public function processCreate($userId, $challengeId, $clientDataJSON, $attestationObject)
    {
        $challenge = $this->getChallenge($challengeId);
        $clientDataJSON = (! empty($clientDataJSON) ? base64_decode(self::toStr($clientDataJSON)) : null) ?: '';
        $attestationObject = (! empty($attestationObject) ? base64_decode(self::toStr($attestationObject)) : null) ?: '';

        $WebAuthn = $this->createWebAuthn();

        /** @var \stdClass $data */
        $data = $WebAuthn->processCreate($clientDataJSON, $attestationObject, $challenge, false, true, false);

        $this->insertUserPasskey(
            $userId,
            bin2hex(self::toStr($data->AAGUID ?? null)),
            bin2hex(self::toStr($data->credentialId ?? null)),
            $data->credentialPublicKey ?? null,
            $data->signatureCounter ?? null
        );

        return true;
    }

    /** @return  array<int|string, mixed> */
    public function getGetArgs()
    {
        $WebAuthn = $this->createWebAuthn();

        $getArgs = $WebAuthn->getGetArgs([], 120, true, true, true, true, true, 'preferred');
        $challengeId = $this->putChallenge($WebAuthn->getChallenge());

        return [
            'challengeId' => $challengeId,
            'options' => $getArgs,
        ];
    }

    /**
     * @param  mixed  $userId
     * @param  mixed  $AAGUID
     * @param  mixed  $credentialId
     * @param  mixed  $publicKey
     * @param  mixed  $counter
     * @return mixed
     */
    public function insertUserPasskey($userId, $AAGUID, $credentialId, $publicKey, $counter)
    {
        $params = [
            'user_id' => $userId,
            'aaguid' => $AAGUID,
            'credential_id' => $credentialId,
            'public_key' => $publicKey,
            'counter' => $counter,
        ];
        Passkey::query()->create($params);
    }

    /**
     * @param  mixed  $challengeId
     * @param  mixed  $id
     * @param  mixed  $clientDataJSON
     * @param  mixed  $authenticatorData
     * @param  mixed  $signature
     * @param  mixed  $userHandle
     * @return mixed
     */
    public function processGet($challengeId, $id, $clientDataJSON, $authenticatorData, $signature, $userHandle)
    {
        $challenge = $this->getChallenge($challengeId);
        $clientDataJSON = (! empty($clientDataJSON) ? base64_decode(self::toStr($clientDataJSON)) : null) ?: '';
        $id = (! empty($id) ? base64_decode(self::toStr($id)) : null) ?: '';
        if ($id === '') {
            throw new RuntimeException(Locale::trans('passkey.passkey_invalid', [], null));
        }
        $authenticatorData = (! empty($authenticatorData) ? base64_decode(self::toStr($authenticatorData)) : null) ?: '';
        $signature = (! empty($signature) ? base64_decode(self::toStr($signature)) : null) ?: '';
        $userHandle = (! empty($userHandle) ? base64_decode(self::toStr($userHandle)) : null) ?: '';

        $WebAuthn = $this->createWebAuthn();

        $passkey = Passkey::query()->where('credential_id', '=', bin2hex($id))->first();
        if ($passkey === null) {
            throw new RuntimeException(Locale::trans('passkey.passkey_unknown', [], null));
        }

        if ($userHandle !== bin2hex((string) $passkey->user_id)) {
            throw new RuntimeException(Locale::trans('passkey.passkey_invalid', [], null));
        }

        try {
            $WebAuthn->processGet($clientDataJSON, $authenticatorData, $signature, $passkey->public_key, $challenge, $passkey->counter, false, true);
        } catch (Exception $e) {
            throw new RuntimeException(Locale::trans('passkey.passkey_error', [], null)."\n".$e->getMessage());
        }

        $signatureCounter = $WebAuthn->getSignatureCounter();
        if ($signatureCounter !== null && $signatureCounter !== (is_numeric($passkey->counter) ? (int) $passkey->counter : 0)) {
            $passkey->update(['counter' => $signatureCounter]);
        }

        $user = $passkey->user;
        if (self::modelMissing($user)) {
            throw new RuntimeException(Locale::trans('passkey.passkey_user_not_found', [], null));
        }
        $user->checkIsNormal();

        $ip = Network::clientIp();
        $userRep = $this->userRepository;
        $userRep->saveLoginLog($user->id, $ip, 'Web', true);

        AuthCookie::setLoginCookie((int) $user->id, null, (int) 0);

        return true;
    }

    /**
     * @param  mixed  $userId
     * @param  mixed  $credentialId
     * @return mixed
     */
    public function delete($userId, $credentialId)
    {
        return Passkey::query()->where('user_id', '=', $userId)->where('credential_id', '=', $credentialId)->delete();
    }

    /**
     * @param  mixed  $userId
     * @return Collection<int, Passkey>
     */
    public function getList($userId)
    {
        return Passkey::query()->where('user_id', '=', $userId)->get();
    }

    /** @return array<string, mixed>|false */
    public function getAaguids()
    {
        $cached = Cache::get('aaguids');
        if ($cached !== null) {
            /** @var array<string, mixed>|false $cached */
            return $cached;
        }

        try {
            $response = Http::timeout(5)->get('https://raw.githubusercontent.com/passkeydeveloper/passkey-authenticator-aaguids/refs/heads/main/combined_aaguid.json');
        } catch (ConnectionException) {
            return false;
        }
        if (! $response->successful()) {
            return false;
        }
        /** @var array<string, mixed> $json */
        $json = $response->json();
        Cache::put('aaguids', $json, 60 * 60 * 24 * 14);

        return $json;
    }

    /** Fallback authenticator icon (URL-encoded inline SVG). */
    public const DEFAULT_ICON = 'data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20216%20216%22%20xml%3Aspace%3D%22preserve%22%3E%3Cg%2F%3E%3Cpath%20style%3D%22fill%3Anone%22%20d%3D%22M0%200h216v216H0z%22%2F%3E%3Cpath%20d%3D%22M172.32%2096.79c0%2013.78-8.48%2025.5-20.29%2029.78l7.14%2011.83-10.57%2013%2010.57%2012.71-17.04%2022.87-12.01-12.82V125.7c-10.68-4.85-18.15-15.97-18.15-28.91%200-17.4%2013.51-31.51%2030.18-31.51%2016.66%200%2030.17%2014.11%2030.17%2031.51m-30.18%204.82c4.02%200%207.28-3.4%207.28-7.6s-3.26-7.61-7.28-7.61-7.28%203.4-7.28%207.61c-.01%204.2%203.26%207.6%207.28%207.6%22%20style%3D%22fill-rule%3Aevenodd%3Bclip-rule%3Aevenodd%3Bfill%3A%23353535%22%2F%3E%3Cpath%20d%3D%22M172.41%2096.88c0%2013.62-8.25%2025.23-19.83%2029.67l6.58%2011.84-9.73%2013%209.73%2012.71-17.03%2023.05v-85.54c4.02%200%207.28-3.41%207.28-7.6%200-4.2-3.26-7.61-7.28-7.61V65.28c16.73%200%2030.28%2014.15%2030.28%2031.6m-52.17%2034.55c-9.75-8-16.3-20.3-17.2-34.27H50.8c-10.96%200-19.84%209.01-19.84%2020.13v25.17c0%205.56%204.44%2010.07%209.92%2010.07h69.44c5.48%200%209.92-4.51%209.92-10.07z%22%20style%3D%22fill-rule%3Aevenodd%3Bclip-rule%3Aevenodd%22%2F%3E%3Cpath%20d%3D%22M73.16%2091.13c-2.42-.46-4.82-.89-7.11-1.86-8.65-3.63-13.69-10.32-15.32-19.77-1.12-6.47-.59-12.87%202.03-18.92%203.72-8.6%2010.39-13.26%2019.15-14.84%205.24-.94%2010.46-.73%2015.5%201.15%207.59%202.82%2012.68%208.26%2015.03%2016.24%202.38%208.05%202.03%2016.1-1.56%2023.72-3.72%207.96-10.21%2012.23-18.42%2013.9-.68.14-1.37.27-2.05.41-2.41-.03-4.83-.03-7.25-.03%22%20style%3D%22fill%3A%23141313%22%2F%3E%3C%2Fsvg%3E';
}
