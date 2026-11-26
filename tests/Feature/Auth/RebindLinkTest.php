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

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        $token = $this->createInvitation('會弄丟手機的人');
        $this->ownerJar = $this->jar;
        $this->newBrowser();
        $this->completeLink($token, new FakeAuthenticator, '阿忘')->assertCreated();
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
