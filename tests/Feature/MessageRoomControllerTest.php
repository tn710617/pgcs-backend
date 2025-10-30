<?php

namespace Tests\Feature;

use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MessageRoomControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_leave_message_room()
    {
        $user = User::factory()->create([
            'current_room_id' => MessageRoom::factory()->create()->id,
        ]);

        $this->actingAs($user, 'simple')
            ->post(route('message-rooms.leave'))
            ->assertNoContent();

        $user->refresh();
        $this->assertNull($user->currentMessageRoom);
    }

    public function test_authenticated_user_can_create_new_room_without_password()
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'New Room',
            ])
            ->assertNoContent();

        // Verify room was created (password is bcrypted null value by controller)
        $this->assertDatabaseHas('message_rooms', [
            'room_name' => 'New Room',
        ]);

        $user->refresh();
        $this->assertNotNull($user->currentMessageRoom);
        $this->assertEquals('New Room', $user->currentMessageRoom->room_name);
    }

    public function test_authenticated_user_can_create_new_room_with_password()
    {
        $user = User::factory()->create();
        $password = 'pass1234';

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'Password Protected Room',
                'password' => $password,
            ])
            ->assertNoContent();

        $messageRoom = MessageRoom::query()->whereRoomName('Password Protected Room')->first();

        $this->assertNotNull($messageRoom->password);
        $this->assertTrue(Hash::check($password, $messageRoom->password));

        $user->refresh();
        $this->assertTrue($user->currentMessageRoom->is($messageRoom));
    }

    public function test_authenticated_user_can_enter_existing_room_without_password()
    {
        $user = User::factory()->create();
        $existingRoom = MessageRoom::factory()->create([
            'room_name' => 'Public Room',
            'password' => null,
        ]);

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'Public Room',
            ])
            ->assertNoContent();

        $user->refresh();
        $this->assertTrue($user->currentMessageRoom->is($existingRoom));
    }

    public function test_authenticated_user_can_enter_existing_password_protected_room_with_correct_password()
    {
        $user = User::factory()->create();
        $password = 'secr1234';
        $protectedRoom = MessageRoom::factory()->create([
            'room_name' => 'Protected Room',
            'password' => Hash::make($password),
        ]);

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'Protected Room',
                'password' => $password,
            ])
            ->assertNoContent();

        $user->refresh();
        $this->assertTrue($user->currentMessageRoom->is($protectedRoom));
    }

    public function test_user_cannot_enter_password_protected_room_with_wrong_password()
    {
        $user = User::factory()->create();
        MessageRoom::factory()->create([
            'room_name' => 'Protected Room',
            'password' => Hash::make('correctp'),
        ]);

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'Protected Room',
                'password' => 'wrongpas',
            ])
            ->assertForbidden();

        $user->refresh();
        $this->assertNull($user->currentMessageRoom);
    }

    public function test_user_cannot_enter_password_protected_room_without_password()
    {
        $user = User::factory()->create();
        MessageRoom::factory()->create([
            'room_name' => 'Protected Room',
            'password' => Hash::make('reqpwd123'),
        ]);

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'Protected Room',
            ])
            ->assertForbidden();

        $user->refresh();
        $this->assertNull($user->currentMessageRoom);
    }

    public function test_user_re_entering_same_room_returns_no_content()
    {
        $room = MessageRoom::factory()->create();
        $user = User::factory()->create([
            'current_room_id' => $room->id,
        ]);

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => $room->room_name,
            ])
            ->assertNoContent();

        $user->refresh();
        $this->assertTrue($user->currentMessageRoom->is($room));
    }

    public function test_user_count_increments_when_entering_new_room()
    {
        $user = User::factory()->create();
        $room = MessageRoom::factory()->create([
            'user_count' => 0,
        ]);

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => $room->room_name,
            ])
            ->assertNoContent();

        $room->refresh();
        $this->assertEquals(1, $room->user_count);
    }

    public function test_user_count_transfers_correctly_when_switching_rooms()
    {
        $oldRoom = MessageRoom::factory()->create([
            'user_count' => 1,
        ]);
        $newRoom = MessageRoom::factory()->create([
            'user_count' => 0,
        ]);
        $user = User::factory()->create([
            'current_room_id' => $oldRoom->id,
        ]);

        $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => $newRoom->room_name,
            ])
            ->assertNoContent();

        $oldRoom->refresh();
        $newRoom->refresh();
        $this->assertEquals(0, $oldRoom->user_count);
        $this->assertEquals(1, $newRoom->user_count);
    }

    public function test_create_or_enter_requires_room_name()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), []);

        $response->assertUnprocessable();
    }

    public function test_room_name_must_not_exceed_max_length()
    {
        $user = User::factory()->create();
        $tooLongName = str_repeat('a', 256);

        $response = $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => $tooLongName,
            ]);

        $response->assertUnprocessable();
    }

    public function test_password_must_be_at_least_4_characters()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'Test Room',
                'password' => 'abc', // Too short
            ]);

        $response->assertUnprocessable();
    }

    public function test_password_must_not_exceed_max_length()
    {
        $user = User::factory()->create();
        $tooLongPassword = str_repeat('a', 9); // Exceeds 8 char limit

        $response = $this->actingAs($user, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => 'Test Room',
                'password' => $tooLongPassword,
            ]);

        $response->assertUnprocessable();
    }

    public function test_multiple_users_can_enter_same_room()
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $room = MessageRoom::factory()->create([
            'user_count' => 0,
        ]);

        $this->actingAs($user1, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => $room->room_name,
            ])
            ->assertNoContent();

        $this->actingAs($user2, 'simple')
            ->postJson(route('message-rooms.create-or-enter'), [
                'room_name' => $room->room_name,
            ])
            ->assertNoContent();

        $room->refresh();
        $this->assertEquals(2, $room->user_count);
    }
}
