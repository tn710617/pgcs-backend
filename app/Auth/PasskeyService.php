<?php

namespace App\Auth;

use App\Models\Passkey;
use Illuminate\Validation\ValidationException;
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;

/**
 * passkey(WebAuthn)的產生選項與驗證。驗章交給 lbuchs/webauthn;
 * 挑戰值存在 session,用一次就丟。
 */
class PasskeyService
{
    private const CREATE_KEY = 'webauthn.create_challenge';

    private const GET_KEY = 'webauthn.get_challenge';

    private function webAuthn(): WebAuthn
    {
        return new WebAuthn(
            config('accounts.webauthn.rp_name'),
            config('accounts.webauthn.rp_id'),
            ['none', 'packed', 'apple', 'android-key', 'android-safetynet', 'fido-u2f', 'tpm'],
            true,
        );
    }

    /**
     * navigator.credentials.create() 的選項。
     *
     * @param  array<int, string>  $excludeCredentialIds  base64url
     */
    public function creationOptions(string $userHandle, string $userName, string $displayName, array $excludeCredentialIds = []): object
    {
        $webAuthn = $this->webAuthn();
        $args = $webAuthn->getCreateArgs(
            $userHandle,
            $userName,
            $displayName,
            config('accounts.webauthn.timeout_seconds'),
            true,          // 要求可探索的憑證(passkey),登入時不必先輸入帳號
            'preferred',
            null,
            array_map(fn (string $id) => ByteBuffer::fromBase64Url($id)->getBinaryString(), $excludeCredentialIds),
        );

        // 不需要裝置證明自己是哪一款;要 direct 時有些瀏覽器會多跳一個詢問
        $args->publicKey->attestation = 'none';

        session()->put(self::CREATE_KEY, $webAuthn->getChallenge()->getBinaryString());

        return $args;
    }

    /**
     * 驗證 navigator.credentials.create() 的回應。
     *
     * @param  array<string, mixed>  $credential
     * @return array{credential_id: string, public_key: string, sign_count: int}
     */
    public function verifyCreation(array $credential): array
    {
        $challenge = session()->pull(self::CREATE_KEY);

        if (! is_string($challenge)) {
            throw $this->failure('沒有進行中的 passkey 綁定,請重新開始。');
        }

        try {
            $data = $this->webAuthn()->processCreate(
                $this->binary($credential, 'clientDataJSON'),
                $this->binary($credential, 'attestationObject'),
                $challenge,
                false,
                true,
                false,
            );
        } catch (WebAuthnException $e) {
            throw $this->failure('passkey 驗證失敗:'.$e->getMessage());
        }

        return [
            'credential_id' => $this->base64Url($data->credentialId),
            'public_key' => $data->credentialPublicKey,
            'sign_count' => (int) $data->signatureCounter,
        ];
    }

    /**
     * navigator.credentials.get() 的選項。不給 $credentialIds 就不指定帳號,讓裝置自己列出 passkey(登入);
     * 給了就只讓裝置拿這幾把出來(已登入的人進有密碼的房)。
     * $requireUserVerification 為 true 時要裝置必須驗本人(刷臉 / 指紋 / 裝置密碼),
     * 給加裝置那一步用(決策 9vsz-3d);登入照舊是 preferred。
     *
     * @param  array<int, string>  $credentialIds  base64url
     */
    public function requestOptions(array $credentialIds = [], bool $requireUserVerification = false): object
    {
        $webAuthn = $this->webAuthn();
        $args = $webAuthn->getGetArgs(
            array_map(fn (string $id) => ByteBuffer::fromBase64Url($id)->getBinaryString(), $credentialIds),
            config('accounts.webauthn.timeout_seconds'),
            requireUserVerification: $requireUserVerification ? 'required' : 'preferred',
        );

        session()->put(self::GET_KEY, $webAuthn->getChallenge()->getBinaryString());

        return $args;
    }

    /**
     * 驗證 navigator.credentials.get() 的回應,成功就回那把 passkey(已更新使用時間與計數)。
     * $requireUserVerification 為 true 時,回應裡沒有「已驗本人」的旗標就算失敗 —— 選項裡寫 required
     * 只是請瀏覽器照做,真正擋住的是這一道(DeviceLinkTest 有測沒驗本人的回應被拒)。
     *
     * @param  array<string, mixed>  $credential
     */
    public function verifyAssertion(array $credential, bool $requireUserVerification = false): Passkey
    {
        $challenge = session()->pull(self::GET_KEY);

        if (! is_string($challenge)) {
            throw $this->failure('沒有進行中的 passkey 登入,請重新開始。');
        }

        $passkey = is_string($credential['id'] ?? null) ? Passkey::findByCredentialId($credential['id']) : null;

        if ($passkey === null) {
            throw $this->failure('這把 passkey 沒有綁在任何帳號上。');
        }

        $webAuthn = $this->webAuthn();

        try {
            $webAuthn->processGet(
                $this->binary($credential, 'clientDataJSON'),
                $this->binary($credential, 'authenticatorData'),
                $this->binary($credential, 'signature'),
                $passkey->public_key,
                $challenge,
                $passkey->sign_count,
                $requireUserVerification,
            );
        } catch (WebAuthnException $e) {
            throw $this->failure('passkey 驗證失敗:'.$e->getMessage());
        }

        $passkey->forceFill([
            'sign_count' => (int) ($webAuthn->getSignatureCounter() ?? $passkey->sign_count),
            'last_used_at' => now(),
        ])->save();

        return $passkey;
    }

    /** @param array<string, mixed> $credential */
    private function binary(array $credential, string $field): string
    {
        $value = $credential['response'][$field] ?? null;

        if (! is_string($value)) {
            throw $this->failure("passkey 回應少了 {$field}。");
        }

        try {
            return ByteBuffer::fromBase64Url($value)->getBinaryString();
        } catch (\Throwable) {
            throw $this->failure("passkey 回應的 {$field} 格式不對。");
        }
    }

    private function base64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function failure(string $message): ValidationException
    {
        return ValidationException::withMessages(['credential' => $message]);
    }
}
