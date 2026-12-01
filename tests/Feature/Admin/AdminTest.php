<?php

namespace Tests\Feature\Admin;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    private array $ownerJar;

    private array $inviteeJar;

    private FakeAuthenticator $inviteeDevice;

    private User $invitee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();
        $token = $this->createInvitation('同事');
        $this->ownerJar = $this->jar;

        $this->newBrowser();
        $this->inviteeDevice = new FakeAuthenticator;
        $this->completeLink($token, $this->inviteeDevice, '同事阿明')->assertCreated();
        $this->inviteeJar = $this->jar;
        $this->invitee = User::where('display_name', '同事阿明')->firstOrFail();
    }

    public function test_invitee_gets_403_on_every_admin_function(): void
    {
        $this->jar = $this->inviteeJar;
        $id = $this->invitee->id;

        $this->browserJson('GET', '/api/admin/invitees')->assertForbidden();
        $this->browserJson('PATCH', "/api/admin/invitees/{$id}", ['note' => 'x'])->assertForbidden();
        $this->browserJson('DELETE', "/api/admin/invitees/{$id}")->assertForbidden();
        $this->browserJson('POST', "/api/admin/invitees/{$id}/rebind-links")->assertForbidden();
        $this->browserJson('GET', '/api/admin/links')->assertForbidden();
        $this->browserJson('POST', '/api/admin/invitations', ['note' => 'x'])->assertForbidden();
        $this->browserJson('PATCH', '/api/admin/links/whatever', ['note' => 'x'])->assertForbidden();
        $this->browserJson('DELETE', '/api/admin/links/whatever')->assertForbidden();
    }

    public function test_owner_lists_invitees_with_note_name_registration_and_last_seen(): void
    {
        $this->jar = $this->ownerJar;

        $this->browserJson('GET', '/api/admin/invitees')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.note', '同事')
            ->assertJsonPath('data.0.display_name', '同事阿明')
            ->assertJsonStructure(['data' => [['id', 'note', 'display_name', 'registered_at', 'last_seen_at']]]);

        $this->assertNotNull($this->browserJson('GET', '/api/admin/invitees')->json('data.0.last_seen_at'));

        $this->browserJson('PATCH', "/api/admin/invitees/{$this->invitee->id}", ['note' => '前同事'])->assertOk();
        $this->browserJson('GET', '/api/admin/invitees')->assertJsonPath('data.0.note', '前同事');
    }

    public function test_owner_lists_only_unused_links(): void
    {
        $this->jar = $this->ownerJar;
        $this->createInvitation('還沒用的');

        $this->browserJson('GET', '/api/admin/links')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.note', '還沒用的')
            ->assertJsonPath('data.0.type', 'invite')
            ->assertJsonStructure(['data' => [['id', 'type', 'note', 'display_name', 'created_at', 'expires_at']]]);
    }

    public function test_removing_an_invitee_logs_them_out_kills_their_passkeys_and_keeps_their_content(): void
    {
        $room = MessageRoom::factory()->create();
        $message = Message::factory()->create(['message_room_id' => $room->id, 'user_id' => $this->invitee->id]);

        $this->jar = $this->inviteeJar;
        $this->self()->assertOk();

        $this->jar = $this->ownerJar;
        $this->browserJson('DELETE', "/api/admin/invitees/{$this->invitee->id}")->assertNoContent();
        $this->browserJson('GET', '/api/admin/invitees')->assertJsonCount(0, 'data');

        // 原本的登入狀態:任何受保護的 API 都 401
        $this->jar = $this->inviteeJar;
        $this->self()->assertUnauthorized();
        $this->browserJson('GET', '/api/passkeys')->assertUnauthorized();
        $this->browserJson('POST', '/api/joined-rooms', ['room_name' => 'x'])->assertUnauthorized();

        // passkey 登入不了
        $this->newBrowser();
        $this->passkeyLogin($this->inviteeDevice)->assertUnprocessable();
        $this->self()->assertUnauthorized();

        // 他留下的內容還在
        $this->assertModelExists($message);
    }

    public function test_removing_an_invitee_lowers_the_head_count_of_every_room_they_had_joined(): void
    {
        $counts = fn () => $this->browserJson('GET', '/api/joined-rooms')->assertOk()->collect('data')
            ->pluck('user_count', 'room_name')->all();
        $this->jar = $this->inviteeJar;
        foreach (['大廳', '書房'] as $name) {
            $this->browserJson('POST', '/api/joined-rooms', ['room_name' => $name, 'create' => true])->assertOk();
        }
        $this->jar = $this->ownerJar;
        foreach (['大廳', '書房', '自己的'] as $name) {
            $this->browserJson('POST', '/api/joined-rooms', ['room_name' => $name, 'create' => true])->assertOk();
        }
        $this->assertSame(['大廳' => 2, '書房' => 2, '自己的' => 1], $counts());

        $this->browserJson('DELETE', "/api/admin/invitees/{$this->invitee->id}")->assertNoContent();

        $this->assertSame(['大廳' => 1, '書房' => 1, '自己的' => 1], $counts());
    }

    public function test_owner_cannot_remove_themself_through_the_invitee_endpoint(): void
    {
        $this->jar = $this->ownerJar;
        $owner = User::where('role', 'owner')->firstOrFail();

        $this->browserJson('DELETE', "/api/admin/invitees/{$owner->id}")->assertNotFound();
        $this->assertModelExists($owner);
    }
}
