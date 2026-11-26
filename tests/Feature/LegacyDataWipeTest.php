<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegacyDataWipeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_go_live_wipe_leaves_zero_accounts_rooms_and_messages(): void
    {
        $room = MessageRoom::factory()->create();
        $user = User::factory()->create(['current_room_id' => $room->id]);
        Message::factory()->count(3)->create(['message_room_id' => $room->id, 'user_id' => $user->id]);

        $migration = require database_path('migrations/2026_11_26_000001_wipe_legacy_users_rooms_messages.php');
        $migration->up();

        $this->assertSame(0, User::count());
        $this->assertSame(0, MessageRoom::count());
        $this->assertSame(0, Message::count());
    }
}
