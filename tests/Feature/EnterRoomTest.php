<?php

namespace Tests\Feature;

use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 輸入房號進房的基本情況與輸入檢查;passkey 與成員名單在 PasswordRoomEntryTest */
class EnterRoomTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    /** @param array<string, mixed> $data */
    private function enter(array $data): TestResponse
    {
        return $this->postJson(route('joined-rooms.store'), $data);
    }

    /** @return list<string> */
    private function joinedNames(): array
    {
        return $this->getJson(route('joined-rooms.index'))->assertOk()->collect('data')->pluck('room_name')->all();
    }

    public function test_a_new_room_without_a_password_can_be_opened_and_the_answer_says_which_room_it_is(): void
    {
        $this->enter(['room_name' => 'New Room', 'create' => true])
            ->assertOk()
            ->assertJsonPath('data.id', MessageRoom::sole()->id)
            ->assertJsonPath('data.room_name', 'New Room')
            ->assertJsonPath('data.has_password', false)
            ->assertJsonPath('data.user_count', 1)
            ->assertJsonPath('data.unread_count', 0)
            ->assertJsonPath('meta.already_joined', false);
    }

    public function test_a_new_room_with_a_password_stores_only_its_hash(): void
    {
        $response = $this->enter(['room_name' => '密室', 'password' => 'pass1234', 'create' => true])
            ->assertOk()->assertJsonPath('data.has_password', true)->assertJsonMissingPath('data.password');

        $this->assertTrue(Hash::check('pass1234', MessageRoom::sole()->password));
        $this->assertStringNotContainsString('pass1234', $response->getContent());
    }

    public function test_an_existing_room_can_be_entered_without_or_with_the_right_password(): void
    {
        MessageRoom::factory()->create(['room_name' => '大廳']);
        MessageRoom::factory()->create(['room_name' => '密室', 'password' => Hash::make('secr1234')]);

        $this->enter(['room_name' => '大廳'])->assertOk();
        $this->enter(['room_name' => '密室', 'password' => 'secr1234'])->assertOk();

        $this->assertSame(['大廳', '密室'], $this->joinedNames());
    }

    public function test_a_password_room_is_not_joined_with_a_wrong_password_or_none(): void
    {
        MessageRoom::factory()->create(['room_name' => '密室', 'password' => Hash::make('correctp')]);

        $this->enter(['room_name' => '密室', 'password' => 'wrongpas'])->assertForbidden();
        $this->enter(['room_name' => '密室'])->assertForbidden();

        $this->assertSame([], $this->joinedNames());
    }

    /** 「最近有新內容」看最後一則的時間;還沒有內容的房以開房時間算(決策 13vsz-2g) */
    public function test_the_last_activity_is_the_newest_content_or_else_when_the_room_was_opened(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $id = $this->enter(['room_name' => 'A', 'create' => true])->json('data.id');
        $opened = now()->toIso8601String();
        $this->travel(1)->hours();
        $activity = fn () => $this->getJson(route('joined-rooms.index'))->json('data.0.last_activity_at');
        $this->assertSame($opened, $activity());

        $this->postJson(route('rooms.messages.store', $id), ['message_content' => 'hi'])->assertCreated();

        $this->assertSame(now()->toIso8601String(), $activity());
    }

    public function test_the_input_is_checked(): void
    {
        $this->enter([])->assertUnprocessable();
        $this->enter(['room_name' => str_repeat('a', 256)])->assertUnprocessable();
        $this->enter(['room_name' => 'Test Room', 'password' => 'abc'])->assertUnprocessable();
        $this->enter(['room_name' => 'Test Room', 'password' => str_repeat('a', 9)])->assertUnprocessable();
    }

    public function test_guests_can_neither_list_enter_unlock_nor_leave(): void
    {
        $this->app['auth']->forgetGuards();
        $id = MessageRoom::factory()->create()->id;

        $this->getJson(route('joined-rooms.index'))->assertUnauthorized();
        $this->enter(['room_name' => 'x'])->assertUnauthorized();
        $this->postJson(route('joined-rooms.unlock', $id))->assertUnauthorized();
        $this->deleteJson(route('joined-rooms.destroy', $id))->assertUnauthorized();
    }
}
