<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_message()
    {
        $this->withoutExceptionHandling();

        $room = MessageRoom::factory()->create();
        $user = User::factory()->joined($room)->create();

        $expectation = [
            'message_content' => '1.1111,-1.1111',
            'user_id' => $user->id,
            'is_hatched' => true,
            'end_at' => '1112',
        ];

        $this->actingAs($user);

        $this->postJson(route('rooms.messages.store', $room), $expectation)
            ->assertCreated();

        $this->assertDatabaseHas('messages', [
            'message_content' => $expectation['message_content'],
            'message_room_id' => $room->id,
        ]);
    }

    public function test_can_index_messages()
    {
        $room = MessageRoom::factory()->create();
        $user = User::factory()->joined($room)->create();

        $messages = Message::factory()->count(10)->create([
            'message_room_id' => $room->id,
            'user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('rooms.messages.index', $room))
            ->assertOk()
            ->assertJsonCount(10, 'data');

        $this->assertEqualsCanonicalizing(
            $messages->pluck('id')->all(),
            $response->collect('data')->pluck('id')->all(),
        );
    }
}
