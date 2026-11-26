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

        $user = User::factory()->create([
            'current_room_id' => MessageRoom::factory()->create()->id,
        ]);

        $expectation = [
            'message_content' => '1.1111,-1.1111',
            'user_id' => $user->id,
            'is_hatched' => true,
            'end_at' => '1112',
        ];

        $this->actingAs($user);

        $this->postJson(route('messages.store'), $expectation)
            ->assertCreated();

        $this->assertDatabaseHas('messages', [
            'message_content' => $expectation['message_content'],
            'message_room_id' => User::find($expectation['user_id'])->currentMessageRoom->id,
        ]);
    }

    public function test_can_index_messages()
    {
        $user = User::factory()->create([
            'current_room_id' => MessageRoom::factory()->create()->id,
        ]);

        $messages = Message::factory()->count(10)->create([
            'message_room_id' => $user->current_room_id,
            'user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('messages.index'))
            ->assertOk()
            ->assertJsonCount(10, 'data');

        $this->assertEqualsCanonicalizing(
            $messages->pluck('id')->all(),
            $response->collect('data')->pluck('id')->all(),
        );
    }
}
