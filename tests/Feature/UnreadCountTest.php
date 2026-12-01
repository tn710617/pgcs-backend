<?php

namespace Tests\Feature;

use App\Events\RoomLeft;
use App\Events\RoomViewed;
use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * 各房未讀數由網站按帳號、按房記住;已讀位置是畫面實際載入的最後一則(決策 13vsz-7a、7b、2i)。
 */
class UnreadCountTest extends TestCase
{
    use RefreshDatabase;

    private MessageRoom $a;

    private MessageRoom $b;

    private User $me;

    private User $mate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = MessageRoom::factory()->create();
        $this->b = MessageRoom::factory()->create();
        $this->me = User::factory()->joined($this->a, $this->b)->create();
        $this->mate = User::factory()->joined($this->a, $this->b)->create();
    }

    /** 走真正的送出;回傳那一則的 id */
    private function say(User $as, MessageRoom $room, string $text = 'hi'): string
    {
        $this->actingAs($as)->postJson(route('rooms.messages.store', $room), ['message_content' => $text])->assertCreated();

        return Message::query()->where('message_room_id', $room->id)->orderByDesc('created_at')->orderByDesc('id')->value('id');
    }

    private function report(User $as, MessageRoom $room, ?string $lastMessageId, string $viewer = 'tab'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as)->postJson(route('room-views.store'), [
            'room_id' => $room->id, 'viewer' => $viewer, 'last_message_id' => $lastMessageId,
        ])->assertOk();
    }

    private function unread(User $as, MessageRoom $room): int
    {
        return $this->actingAs($as)->getJson(route('joined-rooms.index'))->assertOk()
            ->collect('data')->firstWhere('id', $room->id)['unread_count'];
    }

    public function test_unread_is_counted_per_account_and_ones_own_content_does_not_count(): void
    {
        $this->say($this->mate, $this->a);
        $this->say($this->mate, $this->a);
        $this->say($this->me, $this->a);

        $this->assertSame(2, $this->unread($this->me, $this->a));
        $this->assertSame(1, $this->unread($this->mate, $this->a));
        $this->assertSame(0, $this->unread($this->me, $this->b));
    }

    /** 加入與別人傳內容在同一秒,也分得出先後 */
    public function test_content_from_before_joining_does_not_count_even_within_the_same_second(): void
    {
        $this->freezeSecond();
        $this->say($this->mate, $this->a, '加入前');
        $late = User::factory()->create();
        $this->actingAs($late)->postJson(route('joined-rooms.store'), ['room_name' => $this->a->room_name])->assertOk();
        $this->assertSame(0, $this->unread($late, $this->a));

        $this->say($this->mate, $this->a, '加入後');

        $this->assertSame(1, $this->unread($late, $this->a));
    }

    public function test_leaving_and_rejoining_starts_from_zero_again(): void
    {
        $this->say($this->mate, $this->a);
        $this->actingAs($this->me)->deleteJson(route('joined-rooms.destroy', $this->a))->assertNoContent();
        $this->postJson(route('joined-rooms.store'), ['room_name' => $this->a->room_name])->assertOk();

        $this->assertSame(0, $this->unread($this->me, $this->a));
    }

    public function test_deleted_and_expired_content_stops_counting(): void
    {
        $this->say($this->mate, $this->a, '到期的');
        $this->travel(2)->days();
        $this->travel(1)->minutes();
        $deleted = $this->say($this->mate, $this->a, '會被刪的');
        $this->say($this->mate, $this->a, '留著的');
        $this->assertSame(3, $this->unread($this->me, $this->a));

        $this->actingAs($this->mate)->deleteJson(route('messages.destroy', $deleted))->assertNoContent();
        $this->assertSame(2, $this->unread($this->me, $this->a));

        $this->artisan('model:prune', ['--model' => [Message::class]])->assertSuccessful();
        $this->assertSame(1, $this->unread($this->me, $this->a));
    }

    public function test_reading_only_advances_to_the_last_message_the_page_loaded(): void
    {
        $this->freezeSecond();
        $loaded = $this->say($this->mate, $this->a, '畫面上有的');
        $this->say($this->mate, $this->a, '畫面還沒載到的');

        $this->report($this->me, $this->a, $loaded)->assertJsonPath('data.unread_count', 1);

        $this->assertSame(1, $this->unread($this->me, $this->a));
    }

    public function test_an_empty_list_marks_nothing_as_read(): void
    {
        $this->say($this->mate, $this->a);

        $this->report($this->me, $this->a, null);

        $this->assertSame(1, $this->unread($this->me, $this->a));
    }

    public function test_the_read_position_never_moves_back(): void
    {
        $first = $this->say($this->mate, $this->a);
        $this->travel(5)->seconds();
        $second = $this->say($this->mate, $this->a);
        $this->report($this->me, $this->a, $second);

        // 另一台還停在舊的列表,晚一步才回報
        $this->report($this->me, $this->a, $first, 'slow-tab')->assertJsonPath('data.unread_count', 0);

        $this->assertSame(0, $this->unread($this->me, $this->a));
    }

    public function test_the_read_position_survives_the_message_it_stopped_at_being_deleted(): void
    {
        $this->say($this->mate, $this->a);
        $last = $this->say($this->mate, $this->a);
        $this->report($this->me, $this->a, $last);

        $this->actingAs($this->mate)->deleteJson(route('messages.destroy', $last))->assertNoContent();

        $this->assertSame(0, $this->unread($this->me, $this->a));
    }

    public function test_reading_one_room_does_not_touch_another_even_with_a_message_id_from_there(): void
    {
        $inA = $this->say($this->mate, $this->a);
        $inB = $this->say($this->mate, $this->b);

        $this->report($this->me, $this->a, $inB);
        $this->assertSame(1, $this->unread($this->me, $this->a));
        $this->assertSame(1, $this->unread($this->me, $this->b));

        $this->report($this->me, $this->a, $inA);
        $this->assertSame(0, $this->unread($this->me, $this->a));
        $this->assertSame(1, $this->unread($this->me, $this->b));
    }

    public function test_twenty_rooms_take_as_many_queries_as_two(): void
    {
        $countQueries = function (User $user): int {
            $this->actingAs($user);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(route('joined-rooms.index'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->getJson(route('joined-rooms.index'));
        $many = User::factory()->joined(...MessageRoom::factory()->count(20)->create()->all())->create();
        // last_seen_at 一分鐘內只寫一次:兩個人都先寫好,才不會多算那一句
        foreach ([$this->me, $many] as $user) {
            $user->forceFill(['last_seen_at' => now()])->save();
        }

        $this->assertSame($countQueries($this->me), $countQueries($many));
        $this->getJson(route('joined-rooms.index'))->assertJsonCount(20, 'data');
    }

    // ── 同帳號的其他畫面得知什麼(13vsz-7b、3a)──────────────────

    public function test_other_screens_of_the_account_learn_which_room_was_read_and_what_is_left(): void
    {
        $read = $this->say($this->mate, $this->a);
        $this->say($this->mate, $this->a);
        $this->say($this->mate, $this->b);
        Event::fake([RoomViewed::class]);

        $this->report($this->me, $this->a, $read, 'laptop');

        Event::assertDispatchedTimes(RoomViewed::class, 1);
        Event::assertDispatched(RoomViewed::class, fn (RoomViewed $event) => array_map(fn ($c) => $c->name, $event->broadcastOn()) === ["private-users.{$this->me->id}"]
            && $event->broadcastWith() === ['room_id' => $this->a->id, 'viewer' => 'laptop', 'unread_count' => 1]);
    }

    public function test_other_screens_of_the_account_learn_which_room_was_left(): void
    {
        Event::fake([RoomLeft::class]);

        $this->actingAs($this->me)->deleteJson(route('joined-rooms.destroy', $this->a), ['viewer' => 'laptop'])->assertNoContent();
        // 已經離開了,再按一次不再通知
        $this->deleteJson(route('joined-rooms.destroy', $this->a), ['viewer' => 'phone'])->assertNoContent();

        Event::assertDispatchedTimes(RoomLeft::class, 1);
        Event::assertDispatched(RoomLeft::class, fn (RoomLeft $event) => array_map(fn ($c) => $c->name, $event->broadcastOn()) === ["private-users.{$this->me->id}"]
            && $event->broadcastWith() === ['room_id' => $this->a->id, 'viewer' => 'laptop']);
    }
}
