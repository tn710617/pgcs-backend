<?php

namespace Tests\Feature\Auth;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class RebindLinkTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    private User $invitee;

    private array $ownerJar;

    private array $oldPhoneJar;

    private FakeAuthenticator $oldPhone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        $token = $this->createInvitation('會弄丟手機的人');
        $this->ownerJar = $this->jar;
        $this->newBrowser();
        $this->oldPhone = new FakeAuthenticator;
        $this->completeLink($token, $this->oldPhone, '阿忘')->assertCreated();
        $this->oldPhoneJar = $this->jar;
        $this->invitee = User::where('display_name', '阿忘')->firstOrFail();
        $this->jar = $this->ownerJar;
    }

    private function createRebindLink(): string
    {
        return $this->browserJson('POST', "/api/admin/invitees/{$this->invitee->id}/rebind-links")
            ->assertCreated()
            ->json('data.token');
    }

    public function test_rebinding_keeps_the_account_and_its_content(): void
    {
        $room = MessageRoom::factory()->create();
        $message = Message::factory()->create([
            'message_room_id' => $room->id,
            'user_id' => $this->invitee->id,
        ]);

        $token = $this->createRebindLink();
        $this->newBrowser();
        $this->browserJson('GET', "/api/account-links/{$token}")
            ->assertOk()
            ->assertJsonPath('data.type', 'rebind')
            ->assertJsonPath('data.display_name', '阿忘');

        $newPhone = new FakeAuthenticator;
        $this->completeLink($token, $newPhone, null)
            ->assertCreated()
            ->assertJsonPath('data.id', $this->invitee->id);

        $this->newBrowser();
        $this->passkeyLogin($newPhone)->assertOk()->assertJsonPath('data.id', $this->invitee->id);

        $this->assertSame(1, User::where('role', 'invitee')->count());
        $this->assertModelExists($message);
        $this->assertSame('會弄丟手機的人', $this->invitee->fresh()->note);
    }

    /**
     * 重新綁定不擋舊的那把:同一個存放處已有這個帳號的 passkey 時,新的蓋掉它;舊的在完成時本來就全部作廢(決策 14vsz-2c)
     */
    public function test_rebind_options_do_not_exclude_the_accounts_existing_passkeys(): void
    {
        $token = $this->createRebindLink();
        $this->newBrowser();

        $this->browserJson('POST', "/api/account-links/{$token}/options")
            ->assertOk()
            ->assertJsonPath('publicKey.excludeCredentials', []);
    }

    public function test_rebinding_kills_every_old_passkey_and_old_login_but_the_new_one_works(): void
    {
        $secondOld = new FakeAuthenticator;
        $this->jar = $this->oldPhoneJar;
        $this->addPasskey($secondOld, '舊平板')->assertCreated();
        $this->jar = $this->ownerJar;

        $token = $this->createRebindLink();
        $this->newBrowser();
        $newPhone = new FakeAuthenticator;
        $this->completeLink($token, $newPhone, null)->assertCreated();

        // 舊裝置上原本的登入狀態失效
        $this->jar = $this->oldPhoneJar;
        $this->self()->assertUnauthorized();

        // 原本綁的兩把都登入不了
        foreach ([$this->oldPhone, $secondOld] as $old) {
            $this->newBrowser();
            $this->passkeyLogin($old)->assertUnprocessable();
            $this->self()->assertUnauthorized();
        }

        // 新綁的那把能登入,帳號身上只剩它
        $this->newBrowser();
        $this->passkeyLogin($newPhone)->assertOk()->assertJsonPath('data.id', $this->invitee->id);
        $this->assertSame(1, $this->invitee->passkeys()->count());
    }

    public function test_a_used_rebind_link_is_rejected_the_second_time(): void
    {
        $token = $this->createRebindLink();
        $this->newBrowser();
        $this->completeLink($token, new FakeAuthenticator, null)->assertCreated();

        $this->newBrowser();
        $this->browserJson('GET', "/api/account-links/{$token}")->assertStatus(410)->assertJsonPath('status', 'used');
        $this->completeLink($token, new FakeAuthenticator, null)->assertStatus(410);
    }

    public function test_a_rebind_link_older_than_seven_days_is_rejected(): void
    {
        $token = $this->createRebindLink();
        $this->newBrowser();
        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->browserJson('GET', "/api/account-links/{$token}")->assertStatus(410)->assertJsonPath('status', 'expired');
        $this->completeLink($token, new FakeAuthenticator, null)->assertStatus(410);
    }

    public function test_a_revoked_rebind_link_is_rejected(): void
    {
        $token = $this->createRebindLink();
        $link = collect($this->browserJson('GET', '/api/admin/links')->json('data'))->firstWhere('type', 'rebind');
        $this->assertSame('阿忘', $link['display_name']);
        $this->browserJson('DELETE', "/api/admin/links/{$link['id']}")->assertNoContent();

        $this->newBrowser();
        $this->browserJson('GET', "/api/account-links/{$token}")->assertStatus(410)->assertJsonPath('status', 'revoked');
        $this->completeLink($token, new FakeAuthenticator, null)->assertStatus(410);
    }
}
