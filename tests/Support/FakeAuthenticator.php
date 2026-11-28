<?php

namespace Tests\Support;

/**
 * 測試用的假 passkey 裝置:真的產生一把 P-256 金鑰,照 WebAuthn 的格式
 * 組出註冊(attestation,格式 "none")與登入(assertion)的回應,
 * 讓後端走的是真正的驗章程式,而不是被替換掉的假驗證。
 */
class FakeAuthenticator
{
    private \OpenSSLAsymmetricKey $key;

    public readonly string $credentialId;

    private int $signCount = 0;

    public function __construct(public readonly string $origin = 'http://localhost')
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            throw new \RuntimeException('無法產生測試用金鑰');
        }

        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    public function credentialIdBase64Url(): string
    {
        return self::b64url($this->credentialId);
    }

    /**
     * 照後端給的建立選項,組出 navigator.credentials.create() 會回的 JSON。
     *
     * @param  array<string, mixed>  $publicKey  後端回的 publicKey 選項
     * @return array<string, mixed>
     */
    public function attest(array $publicKey): array
    {
        $rpId = $publicKey['rp']['id'];
        $clientDataJson = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $publicKey['challenge'],
            'origin' => $this->origin,
        ], JSON_UNESCAPED_SLASHES);

        $details = openssl_pkey_get_details($this->key);
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        // COSE_Key: kty=EC2(2), alg=ES256(-7), crv=P-256(1), x, y
        $coseKey = Cbor::map([
            [1, 2],
            [3, -7],
            [-1, 1],
            [-2, Cbor::bytes($x)],
            [-3, Cbor::bytes($y)],
        ]);

        $authData = hash('sha256', $rpId, true)
            .chr(0x01 | 0x04 | 0x40) // UP | UV | AT
            .pack('N', $this->signCount)
            .str_repeat("\0", 16) // AAGUID
            .pack('n', strlen($this->credentialId))
            .$this->credentialId
            .$coseKey;

        $attestationObject = Cbor::map([
            ['fmt', 'none'],
            ['attStmt', Cbor::RAW_EMPTY_MAP],
            ['authData', Cbor::bytes($authData)],
        ]);

        return [
            'id' => $this->credentialIdBase64Url(),
            'rawId' => $this->credentialIdBase64Url(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64url($clientDataJson),
                'attestationObject' => self::b64url($attestationObject),
            ],
        ];
    }

    /**
     * 照後端給的登入選項,組出 navigator.credentials.get() 會回的 JSON。
     *
     * @param  array<string, mixed>  $publicKey
     * @return array<string, mixed>
     */
    public function assert(array $publicKey, string $userHandle = '', bool $userVerified = true): array
    {
        $rpId = $publicKey['rpId'];
        $clientDataJson = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $publicKey['challenge'],
            'origin' => $this->origin,
        ], JSON_UNESCAPED_SLASHES);

        $this->signCount++;
        // $userVerified = false 模擬只碰了一下、沒刷臉 / 指紋 / 裝置密碼的裝置(只有 UP)
        $authData = hash('sha256', $rpId, true)
            .chr($userVerified ? 0x01 | 0x04 : 0x01) // UP | UV
            .pack('N', $this->signCount);

        openssl_sign($authData.hash('sha256', $clientDataJson, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return [
            'id' => $this->credentialIdBase64Url(),
            'rawId' => $this->credentialIdBase64Url(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64url($clientDataJson),
                'authenticatorData' => self::b64url($authData),
                'signature' => self::b64url($signature),
                'userHandle' => self::b64url($userHandle),
            ],
        ];
    }

    public static function b64url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
