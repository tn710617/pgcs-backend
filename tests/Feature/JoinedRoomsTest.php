<?php

namespace Tests\Feature;

use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 同時待在多間房:進房即加入,按「離開」才退出那一間(決策 13vsz-2a、2d、2i、2j)。
 */
class JoinedRoomsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /** 進一間沒密碼的房(還沒有就開),回傳房間編號 */
    private function enter(string $name, ?User $as = null): string
    {
        return $this->actingAs($as ?? $this->user)
            ->postJson(route('joined-rooms.store'), ['room_name' => $name, 'create' => true])
            ->assertOk()
            ->json('data.id');
    }

    private function leave(string $roomId, ?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->user)->deleteJson(route('joined-rooms.destroy', $roomId));
    }

    /** @return list<string> */
    private function joinedNames(?User $as = null): array
    {
        return $this->actingAs($as ?? $this->user)->getJson(route('joined-rooms.index'))->assertOk()
            ->collect('data')->pluck('room_name')->all();
    }

    private function headCount(string $roomId, User $as): int
    {
        return $this->actingAs($as)->getJson(route('joined-rooms.index'))->assertOk()
            ->collect('data')->firstWhere('id', $roomId)['user_count'];
    }

    public function test_entering_a_second_room_keeps_the_first_one_joined(): void
    {
        $this->enter('A');
        $this->enter('B');

        $this->assertSame(['A', 'B'], $this->joinedNames());
    }

    public function test_leaving_one_room_only_leaves_that_one(): void
    {
        $a = $this->enter('A');
        $this->enter('B');

        $this->leave($a)->assertNoContent();

        $this->assertSame(['B'], $this->joinedNames());
    }

    public function test_leaving_a_room_twice_is_harmless(): void
    {
        $a = $this->enter('A');
        $this->leave($a)->assertNoContent();

        $this->leave($a)->assertNoContent();

        $this->assertSame([], $this->joinedNames());
    }

    public function test_twenty_rooms_can_be_joined_and_come_back_in_joining_order(): void
    {
        // 名字刻意與加入順序相反:順序不是照名字排出來的
        $names = array_map(fn (int $i) => sprintf('房%02d', 20 - $i), range(0, 19));
        foreach ($names as $name) {
            $this->enter($name);
        }

        $this->assertSame($names, $this->joinedNames());
    }

    public function test_rejoining_after_leaving_goes_to_the_end(): void
    {
        $a = $this->enter('A');
        $this->enter('B');
        $this->enter('C');

        $this->leave($a)->assertNoContent();
        $this->enter('A');

        $this->assertSame(['B', 'C', 'A'], $this->joinedNames());
    }

    public function test_joined_rooms_are_per_account(): void
    {
        $this->enter('A');
        $other = User::factory()->create();
        $this->enter('B', $other);

        $this->assertSame(['A'], $this->joinedNames());
        $this->assertSame(['B'], $this->joinedNames($other));
    }

    // ── 人數(13vsz-2j)─────────────────────────────────

    public function test_an_account_in_two_rooms_counts_once_in_each_and_leaving_lowers_only_that_one(): void
    {
        $mate = User::factory()->create();
        $a = $this->enter('A');
        $b = $this->enter('B');
        $this->enter('A', $mate);
        $this->enter('B', $mate);
        $this->assertSame(2, $this->headCount($a, $mate));
        $this->assertSame(2, $this->headCount($b, $mate));

        $this->leave($a)->assertNoContent();

        $this->assertSame(1, $this->headCount($a, $mate));
        $this->assertSame(2, $this->headCount($b, $mate));
    }

    /** 同帳號的第二台進同一間:已經加入了,仍算一人 */
    public function test_the_same_account_entering_from_a_second_device_still_counts_once(): void
    {
        $a = $this->enter('A');
        $this->enter('A');

        $this->assertSame(1, $this->headCount($a, $this->user));
    }

    public function test_a_room_deleted_for_being_idle_disappears_from_everyones_joined_rooms(): void
    {
        $mate = User::factory()->create();
        $this->enter('舊房');
        $this->enter('舊房', $mate);
        $this->travel(20)->days();
        $this->enter('新房');
        $this->travel(11)->days();

        $this->artisan('model:prune', ['--model' => [MessageRoom::class]])->assertSuccessful();

        $this->assertSame(['新房'], $this->joinedNames());
        $this->assertSame([], $this->joinedNames($mate));

        // 同名再開是一間新的,沒有人自動回到裡面
        $this->enter('舊房');
        $this->assertSame([], $this->joinedNames($mate));
    }
}
