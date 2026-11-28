<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 房間 30 天內沒有任何新內容就刪,密碼一起刪;同名再開是全新房間(決策 2vsz-2b)。
 */
class RoomPruningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
    }

    private function enter(User $user, string $name, ?string $password = null)
    {
        return $this->actingAs($user)->postJson(route('message-rooms.create-or-enter'), array_filter([
            'room_name' => $name,
            'password' => $password,
            'create' => true,
        ]));
    }

    public function test_a_room_whose_last_content_is_over_30_days_old_is_deleted_with_its_password_and_the_name_starts_fresh(): void
    {
        $alice = User::factory()->create();
        $this->enter($alice, '秘密基地', 'abcd')->assertNoContent();
        $oldRoom = MessageRoom::sole();
        $this->postJson(route('messages.store'), ['message_content' => 'hi'])->assertCreated();

        $this->travel(30)->days();
        $this->travel(1)->minutes();
        $this->artisan('model:prune')->assertSuccessful();

        $this->assertNull(MessageRoom::find($oldRoom->id));
        $this->assertNull($alice->fresh()->current_room_id, '房間刪了,人不再指著它');

        $bob = User::factory()->create();
        $this->enter($bob, '秘密基地')->assertNoContent();
        $newRoom = MessageRoom::sole();
        $this->assertNotSame($oldRoom->id, $newRoom->id);
        $this->assertNull($newRoom->password, '舊密碼跟著舊房間一起刪了');
    }

    public function test_pruning_a_password_room_deletes_its_member_list_and_the_same_name_reopens_with_no_members(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->enter($alice, '秘密基地', 'abcd')->assertNoContent();
        $this->enter($bob, '秘密基地', 'abcd')->assertNoContent();
        $oldRoom = MessageRoom::sole();
        $this->assertSame(2, $oldRoom->members()->count());

        $this->travel(31)->days();
        $this->artisan('model:prune')->assertSuccessful();

        $this->assertSame(0, \DB::table('message_room_members')->where('message_room_id', $oldRoom->id)->count(), '名單隨房間一起刪(決策 7vsz-4c)');

        // 同名再開:開房的人設了新密碼,其他舊成員不在名單裡,要打新密碼才進得去
        $this->enter($alice, '秘密基地', 'wxyz')->assertNoContent();
        $newRoom = MessageRoom::sole();
        $this->assertNotSame($oldRoom->id, $newRoom->id);
        $this->assertSame([$alice->id], $newRoom->members()->pluck('users.id')->all());
        $this->actingAs($bob)->postJson(route('message-rooms.create-or-enter'), ['room_name' => '秘密基地'])
            ->assertForbidden()->assertJsonPath('reason', 'password_required');
    }

    public function test_a_room_with_new_content_within_30_days_is_kept(): void
    {
        $alice = User::factory()->create();
        $this->enter($alice, '常用')->assertNoContent();

        $this->travel(29)->days();
        $this->postJson(route('messages.store'), ['message_content' => 'still here'])->assertCreated();
        $this->travel(29)->days();
        $this->artisan('model:prune')->assertSuccessful();

        $this->assertSame(1, MessageRoom::count());
    }

    public function test_an_empty_room_counts_from_when_it_was_opened(): void
    {
        $alice = User::factory()->create();
        $this->enter($alice, '空房')->assertNoContent();

        $this->travel(29)->days();
        $this->artisan('model:prune')->assertSuccessful();
        $this->assertSame(1, MessageRoom::count());

        $this->travel(2)->days();
        $this->artisan('model:prune')->assertSuccessful();
        $this->assertSame(0, MessageRoom::count());
    }

    public function test_pruning_a_room_also_removes_any_content_and_files_left_in_it(): void
    {
        $room = MessageRoom::factory()->create(['last_message_at' => now()->subDays(31)]);
        $user = User::factory()->create();
        Storage::disk('uploads')->put("{$room->id}/f", 'x');
        Message::create([
            'message_room_id' => $room->id,
            'user_id' => $user->id,
            'file_path' => "{$room->id}/f",
            'file_name' => 'f',
            'file_size' => 1,
            'file_mime' => 'text/plain',
        ]);
        Message::query()->update(['created_at' => now()->addMinute()]);

        $this->artisan('model:prune', ['--model' => [MessageRoom::class]])->assertSuccessful();

        $this->assertSame(0, Message::count());
        Storage::disk('uploads')->assertMissing("{$room->id}/f");
    }
}
