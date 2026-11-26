<?php

namespace Tests\Feature;

use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccountHelpers;
use Tests\TestCase;

/**
 * 「文字與檔案」那張票(04vsz)直接沿用的接口:房間的即時頻道只讓
 * 已登入且在那間房的人訂閱。
 */
class BroadcastChannelAuthTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    private MessageRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        $this->app->make(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');

        $this->room = MessageRoom::factory()->create();
    }

    private function subscribe(): \Illuminate\Testing\TestResponse
    {
        return $this->browserJson('POST', '/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-messageRooms.{$this->room->id}",
        ]);
    }

    public function test_guest_cannot_subscribe(): void
    {
        $this->subscribe()->assertForbidden();
    }

    public function test_logged_in_user_not_in_the_room_cannot_subscribe(): void
    {
        $this->actAsOwnerInBrowser();

        $this->subscribe()->assertForbidden();
    }

    public function test_logged_in_user_in_the_room_can_subscribe(): void
    {
        $this->actAsOwnerInBrowser();
        $this->browserJson('POST', '/api/message-rooms/create-or-enter', ['room_name' => $this->room->room_name])
            ->assertNoContent();

        $this->subscribe()->assertOk()->assertJsonStructure(['auth']);
    }

    public function test_the_old_user_id_bearer_cannot_subscribe(): void
    {
        $user = User::factory()->create(['current_room_id' => $this->room->id]);

        $this->withHeader('Authorization', "Bearer {$user->id}")
            ->postJson('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-messageRooms.{$this->room->id}",
            ])
            ->assertForbidden();
    }
}
