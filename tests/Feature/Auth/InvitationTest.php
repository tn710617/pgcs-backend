<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();
    }

    public function test_creating_an_invitation_without_a_note_is_rejected(): void
    {
        $this->browserJson('POST', '/api/admin/invitations', [])->assertUnprocessable();
        $this->browserJson('POST', '/api/admin/invitations', ['note' => '   '])->assertUnprocessable();
    }

    public function test_registering_through_the_link_creates_an_invitee_with_the_chosen_display_name(): void
    {
        $token = $this->createInvitation('大學同學');
        $this->newBrowser();

        $this->browserJson('GET', "/api/account-links/{$token}")
            ->assertOk()
            ->assertJsonPath('data.type', 'invite');

        $device = new FakeAuthenticator;
        $this->completeLink($token, $device, '小美')
            ->assertCreated()
            ->assertJsonPath('data.display_name', '小美')
            ->assertJsonPath('data.role', 'invitee');

        $this->self()->assertOk()->assertJsonPath('data.display_name', '小美');

        $invitee = User::where('display_name', '小美')->firstOrFail();
        $this->assertSame('invitee', $invitee->role);
        $this->assertSame('大學同學', $invitee->note);

        // 之後用 passkey 登入
        $this->newBrowser();
        $this->passkeyLogin($device)->assertOk()->assertJsonPath('data.display_name', '小美');
    }

    /** 新人還沒有 passkey,邀請的建立選項沒有要擋的(決策 14vsz-2c) */
    public function test_invitation_options_exclude_nothing(): void
    {
        $token = $this->createInvitation('新來的');
        $this->newBrowser();

        $this->browserJson('POST', "/api/account-links/{$token}/options", ['display_name' => '新人'])
            ->assertOk()
            ->assertJsonPath('publicKey.excludeCredentials', []);
    }

    public function test_a_used_invitation_is_rejected_the_second_time(): void
    {
        $token = $this->createInvitation();
        $this->newBrowser();
        $this->completeLink($token, new FakeAuthenticator, '第一位')->assertCreated();

        $this->newBrowser();
        $this->browserJson('GET', "/api/account-links/{$token}")
            ->assertStatus(410)
            ->assertJsonPath('status', 'used');
        $this->completeLink($token, new FakeAuthenticator, '第二位')->assertStatus(410);

        $this->assertSame(0, User::where('display_name', '第二位')->count());
    }

    public function test_an_invitation_older_than_seven_days_is_rejected(): void
    {
        $token = $this->createInvitation();
        $this->newBrowser();

        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->browserJson('GET', "/api/account-links/{$token}")
            ->assertStatus(410)
            ->assertJsonPath('status', 'expired');
        $this->completeLink($token, new FakeAuthenticator)->assertStatus(410);
    }

    public function test_a_revoked_invitation_is_rejected(): void
    {
        $token = $this->createInvitation();
        $linkId = $this->browserJson('GET', '/api/admin/links')->json('data.0.id');
        $this->browserJson('DELETE', "/api/admin/links/{$linkId}")->assertNoContent();

        $this->newBrowser();
        $this->browserJson('GET', "/api/account-links/{$token}")
            ->assertStatus(410)
            ->assertJsonPath('status', 'revoked');
        $this->completeLink($token, new FakeAuthenticator)->assertStatus(410);
    }

    public function test_an_invitation_revoked_between_options_and_complete_is_rejected(): void
    {
        $token = $this->createInvitation();
        $linkId = $this->browserJson('GET', '/api/admin/links')->json('data.0.id');
        $ownerJar = $this->jar;

        $this->newBrowser();
        $options = $this->browserJson('POST', "/api/account-links/{$token}/options", ['display_name' => '慢郎中'])
            ->assertOk();
        $inviteeJar = $this->jar;

        $this->jar = $ownerJar;
        $this->browserJson('DELETE', "/api/admin/links/{$linkId}")->assertNoContent();

        $this->jar = $inviteeJar;
        $this->browserJson('POST', "/api/account-links/{$token}/complete", [
            'device_name' => '手機',
            'credential' => (new FakeAuthenticator)->attest($options->json('publicKey')),
        ])->assertStatus(410);
        $this->assertSame(0, User::where('display_name', '慢郎中')->count());
    }

    public function test_an_unknown_token_is_not_found(): void
    {
        $this->newBrowser();
        $this->browserJson('GET', '/api/account-links/not-a-real-token')->assertNotFound();
    }

    public function test_the_invitation_note_can_be_edited_later(): void
    {
        $this->createInvitation('先寫的');
        $linkId = $this->browserJson('GET', '/api/admin/links')->json('data.0.id');

        $this->browserJson('PATCH', "/api/admin/links/{$linkId}", ['note' => '後改的'])->assertOk();
        $this->browserJson('PATCH', "/api/admin/links/{$linkId}", ['note' => ''])->assertUnprocessable();

        $this->browserJson('GET', '/api/admin/links')->assertJsonPath('data.0.note', '後改的');
    }
}
