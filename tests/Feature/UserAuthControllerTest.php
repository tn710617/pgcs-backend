<?php

namespace Tests\Feature;

use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserAuthControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_get_self_info()
    {
        $user = User::factory([
            'current_room_id' => MessageRoom::factory()->create(),
        ])->create();

        $this->actingAs($user)
            ->getJson(route('users.auth.get-self'))
            ->assertJson([
                'data' => [
                    'id' => $user->id,
                    'display_name' => $user->display_name,
                    'role' => 'invitee',
                    'has_passkey' => false,
                    'current_room' => [
                        'id' => $user->currentMessageRoom->id,
                        'room_name' => $user->currentMessageRoom->room_name,
                    ],
                ],
            ]);
    }

    public function test_guest_gets_401_on_self()
    {
        $this->getJson(route('users.auth.get-self'))->assertUnauthorized();
    }
}
