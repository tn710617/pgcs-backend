<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

/**
 * 走真正 API 的登入 / 綁 passkey / 邀請流程。搭配 EmulatesBrowser 使用。
 */
trait AccountHelpers
{
    use EmulatesBrowser;

    protected string $ownerEmail = 'owner@example.com';

    protected string $ownerPassword = 'correct horse battery staple';

    protected function configureOwner(): void
    {
        config([
            'accounts.owner.email' => $this->ownerEmail,
            'accounts.owner.password_hash' => Hash::make($this->ownerPassword),
        ]);
    }

    protected function ownerPasswordLogin(?string $email = null, ?string $password = null): TestResponse
    {
        return $this->browserJson('POST', '/api/auth/owner/login', [
            'email' => $email ?? $this->ownerEmail,
            'password' => $password ?? $this->ownerPassword,
        ]);
    }

    protected function addPasskey(FakeAuthenticator $device, string $name = '測試裝置'): TestResponse
    {
        $options = $this->browserJson('POST', '/api/passkeys/options')->assertOk();

        return $this->browserJson('POST', '/api/passkeys', [
            'name' => $name,
            'credential' => $device->attest($options->json('publicKey')),
        ]);
    }

    protected function passkeyLogin(FakeAuthenticator $device): TestResponse
    {
        $options = $this->browserJson('POST', '/api/auth/passkey/options')->assertOk();

        return $this->browserJson('POST', '/api/auth/passkey/login', [
            'credential' => $device->assert($options->json('publicKey')),
        ]);
    }

    protected function self(): TestResponse
    {
        return $this->browserJson('GET', '/api/users/self');
    }

    /** 以擁有者身分(目前這台瀏覽器已登入)產生邀請,回傳連結裡的 token */
    protected function createInvitation(string $note = '小明'): string
    {
        return $this->browserJson('POST', '/api/admin/invitations', ['note' => $note])
            ->assertCreated()
            ->json('data.token');
    }

    protected function completeLink(string $token, FakeAuthenticator $device, ?string $displayName = '受邀者'): TestResponse
    {
        $options = $this->browserJson('POST', "/api/account-links/{$token}/options", array_filter([
            'display_name' => $displayName,
        ]));

        if (! $options->isOk()) {
            return $options;
        }

        return $this->browserJson('POST', "/api/account-links/{$token}/complete", [
            'device_name' => '受邀者的手機',
            'credential' => $device->attest($options->json('publicKey')),
        ]);
    }

    /** 擁有者在這台瀏覽器用密碼登入(必要時先設定擁有者) */
    protected function actAsOwnerInBrowser(): void
    {
        $this->configureOwner();
        $this->ownerPasswordLogin()->assertOk();
    }
}
