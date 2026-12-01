<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** 上線時把每個帳號目前那間轉成已加入(決策 13vsz-8a) */
class JoinedRoomsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_everyones_current_room_becomes_joined_from_now_with_nothing_unread(): void
    {
        $open = MessageRoom::factory()->create();
        $locked = MessageRoom::factory()->create(['password' => Hash::make('abcd')]);
        $sender = User::factory()->create(['current_room_id' => $open->id]);
        $reader = User::factory()->create(['current_room_id' => $open->id]);
        $inLocked = User::factory()->create(['current_room_id' => $locked->id]);
        $nowhere = User::factory()->create();
        $gone = User::factory()->create(['current_room_id' => '01aaaaaaaaaaaaaaaaaaaaaaaa']);
        Message::factory()->count(3)->create(['message_room_id' => $open->id, 'user_id' => $sender->id]);
        // 別人在名單上、但 $inLocked 不在:轉移兩邊都不准動
        $locked->members()->attach($nowhere->id);
        $this->freezeSecond();
        $this->travel(1)->hours();

        $migration = require database_path('migrations/2026_12_01_000002_join_current_rooms.php');
        $migration->up();
        $first = DB::table('joined_rooms')->orderBy('id')->get();
        $this->travel(1)->hours();
        $migration->up(); // 重跑不重複,也不改已經轉好的
        $this->assertEquals($first, DB::table('joined_rooms')->orderBy('id')->get());
        $this->travelBack();

        $rooms = fn (User $user) => $this->actingAs($user)->getJson(route('joined-rooms.index'))->assertOk()->collect('data')
            ->map(fn (array $room) => [$room['id'], $room['unread_count']])->all();
        $this->assertSame([[$open->id, 0]], $rooms($reader));
        $this->assertSame([[$open->id, 0]], $rooms($sender));
        $this->assertSame([[$locked->id, 0]], $rooms($inLocked));
        $this->assertSame([], $rooms($nowhere));
        $this->assertSame([], $rooms($gone));
        $this->assertSame([$nowhere->id], $locked->members()->pluck('users.id')->all());

        $this->actingAs($sender)->postJson(route('rooms.messages.store', $open), ['message_content' => '上線之後的'])->assertCreated();
        $this->assertSame([[$open->id, 1]], $rooms($reader));
    }

    public function test_the_joining_time_is_the_moment_of_the_transfer(): void
    {
        User::factory()->create(['current_room_id' => MessageRoom::factory()->create()->id]);
        $this->travelTo('2026-12-05 08:00:00');

        (require database_path('migrations/2026_12_01_000002_join_current_rooms.php'))->up();

        $this->assertSame('2026-12-05 08:00:00', DB::table('joined_rooms')->sole()->joined_at);
    }
}
