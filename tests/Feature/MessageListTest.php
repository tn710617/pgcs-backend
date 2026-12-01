<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 房間的內容列表:越新的越下面,一次 20 則,帶 `before` 往前取更早的(票 06vsz,決策 5vsz-2a、5vsz-2e)。
 */
class MessageListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MessageRoom $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->room = MessageRoom::factory()->create();
        $this->user = User::factory()->joined($this->room)->create();
        $this->actingAs($this->user);
    }

    /** 照給的建立時間建幾則;同一個時間的幾則照建立順序(ULID 由小到大) */
    private function seedMessages(array $createdAts, ?string $roomId = null): array
    {
        $texts = [];
        foreach ($createdAts as $at) {
            $text = 'm'.str_pad((string) Message::count(), 3, '0', STR_PAD_LEFT);
            Message::factory()->create([
                'message_room_id' => $roomId ?? $this->room->id,
                'user_id' => $this->user->id,
                'message_content' => $text,
                'created_at' => $at,
            ]);
            $texts[] = $text;
        }

        return $texts;
    }

    private function list(?string $before = null)
    {
        return $this->getJson(route('rooms.messages.index', ['room' => $this->room] + array_filter(['before' => $before])))->assertOk();
    }

    private function since(Message $oldest)
    {
        return $this->getJson(route('rooms.messages.index', [
            'room' => $this->room,
            'since' => $oldest->created_at->toIso8601String(),
            'since_id' => $oldest->id,
        ]));
    }

    public function test_the_list_is_oldest_first_so_the_newest_is_at_the_bottom(): void
    {
        foreach (['first', 'second', 'third'] as $text) {
            $this->postJson(route('rooms.messages.store', $this->room), ['message_content' => $text])->assertCreated();
            $this->travel(1)->seconds();
        }

        $this->assertSame(
            ['first', 'second', 'third'],
            $this->list()->collect('data')->pluck('message_content')->all(),
        );
    }

    public function test_messages_sent_within_the_same_second_keep_their_sending_order(): void
    {
        $this->freezeSecond();
        foreach (['first', 'second', 'third'] as $text) {
            $this->postJson(route('rooms.messages.store', $this->room), ['message_content' => $text])->assertCreated();
        }

        $this->assertSame(
            ['first', 'second', 'third'],
            $this->list()->collect('data')->pluck('message_content')->all(),
        );
    }

    public function test_without_a_cursor_it_returns_the_newest_20_and_says_there_are_older_ones(): void
    {
        $start = Carbon::now()->subHour()->startOfSecond();
        $texts = $this->seedMessages(array_map(fn ($i) => $start->copy()->addSeconds($i), range(0, 24)));

        $response = $this->list();

        $this->assertSame(array_slice($texts, 5), $response->collect('data')->pluck('message_content')->all());
        $this->assertNotNull($response->json('meta.before'));
    }

    public function test_paging_back_returns_every_message_once_including_many_in_the_same_second(): void
    {
        $start = Carbon::now()->subHour()->startOfSecond();
        // 47 則,有好幾段落在同一秒、而且跨過每 20 則的邊界
        $createdAts = [];
        foreach ([7, 15, 1, 12, 9, 3] as $second => $howMany) {
            for ($i = 0; $i < $howMany; $i++) {
                $createdAts[] = $start->copy()->addSeconds($second);
            }
        }
        $texts = $this->seedMessages($createdAts);
        // 別的房間的內容夾在中間,不該被取到
        $this->seedMessages([$start->copy()->addSeconds(2), $start->copy()->addSeconds(4)], MessageRoom::factory()->create()->id);

        $seen = [];
        $pages = 0;
        $before = null;
        do {
            $response = $this->list($before);
            $page = $response->collect('data')->pluck('message_content')->all();
            $this->assertLessThanOrEqual(20, count($page));
            $seen = array_merge($page, $seen);
            $before = $response->json('meta.before');
            $pages++;
        } while ($before !== null && $pages < 10);

        $this->assertSame($texts, $seen);
        $this->assertSame(3, $pages);
    }

    public function test_when_nothing_older_remains_the_cursor_is_null(): void
    {
        $start = Carbon::now()->subHour()->startOfSecond();
        $texts = $this->seedMessages(array_map(fn ($i) => $start->copy()->addSeconds($i), range(0, 19)));

        $response = $this->list();

        $this->assertSame($texts, $response->collect('data')->pluck('message_content')->all());
        $this->assertNull($response->json('meta.before'));
    }

    public function test_the_cursor_still_works_after_the_message_it_came_from_is_deleted(): void
    {
        $start = Carbon::now()->subHour()->startOfSecond();
        $texts = $this->seedMessages(array_map(fn ($i) => $start->copy()->addSeconds(intdiv($i, 3)), range(0, 29)));

        $before = $this->list()->json('meta.before');
        // 第一頁最舊的那一則(游標就是從它算的)被刪掉
        Message::where('message_content', $texts[10])->delete();

        $this->assertSame(
            array_slice($texts, 0, 10),
            $this->list($before)->collect('data')->pluck('message_content')->all(),
        );
    }

    public function test_the_creation_time_says_which_timezone_it_is_in(): void
    {
        $this->seedMessages([Carbon::parse('2026-11-27 06:30:15', 'UTC')]);

        $this->assertSame('2026-11-27T06:30:15+00:00', $this->list()->json('data.0.created_at'));
    }

    public function test_since_returns_everything_from_that_message_to_the_newest_and_paging_back_continues_from_there(): void
    {
        $start = Carbon::now()->subHour()->startOfSecond();
        // 同一秒好幾則,`since` 那一則夾在同一秒的中間
        $texts = $this->seedMessages(array_map(fn ($i) => $start->copy()->addSeconds(intdiv($i, 4)), range(0, 49)));
        $oldest = Message::where('message_content', $texts[10])->sole();

        $response = $this->since($oldest)->assertOk();

        $this->assertSame(array_slice($texts, 10), $response->collect('data')->pluck('message_content')->all());
        $before = $response->json('meta.before');
        $this->assertNotNull($before);
        $this->assertSame(array_slice($texts, 0, 10), $this->list($before)->collect('data')->pluck('message_content')->all());

        // 從第一頁最舊那一則重抓,拿到的游標與第一頁給的是同一串
        $firstPage = $this->list();
        $firstOldest = Message::find($firstPage->json('data.0.id'));
        $this->assertSame($firstPage->json('meta.before'), $this->since($firstOldest)->json('meta.before'));
    }

    public function test_since_says_nothing_older_when_it_starts_at_the_oldest(): void
    {
        $start = Carbon::now()->subHour()->startOfSecond();
        $texts = $this->seedMessages(array_map(fn ($i) => $start->copy()->addSeconds($i), range(0, 24)));

        $response = $this->since(Message::where('message_content', $texts[0])->sole())->assertOk();

        $this->assertCount(25, $response->json('data'));
        $this->assertNull($response->json('meta.before'));
    }

    public function test_since_still_works_after_that_message_is_deleted(): void
    {
        $start = Carbon::now()->subHour()->startOfSecond();
        $texts = $this->seedMessages(array_map(fn ($i) => $start->copy()->addSeconds(intdiv($i, 3)), range(0, 29)));
        $oldest = Message::where('message_content', $texts[10])->sole();
        $oldest->delete();

        $response = $this->since($oldest)->assertOk();

        $this->assertSame(array_slice($texts, 11), $response->collect('data')->pluck('message_content')->all());
        $this->assertSame(array_slice($texts, 0, 10), $this->list($response->json('meta.before'))->collect('data')->pluck('message_content')->all());
    }

    public function test_since_accepts_a_time_written_in_another_timezone(): void
    {
        $texts = $this->seedMessages([
            Carbon::parse('2026-11-27 06:30:14', 'UTC'),
            Carbon::parse('2026-11-27 06:30:15', 'UTC'),
            Carbon::parse('2026-11-27 06:30:16', 'UTC'),
        ]);
        $second = Message::where('message_content', $texts[1])->sole();

        $response = $this->getJson(route('rooms.messages.index', ['room' => $this->room, 'since' => '2026-11-27T14:30:15+08:00', 'since_id' => $second->id]))->assertOk();

        $this->assertSame(array_slice($texts, 1), $response->collect('data')->pluck('message_content')->all());
    }

    public function test_since_without_its_id_or_with_a_non_date_is_rejected(): void
    {
        $this->getJson(route('rooms.messages.index', ['room' => $this->room, 'since' => '2026-11-27T06:30:15+00:00']))->assertUnprocessable();
        $this->getJson(route('rooms.messages.index', ['room' => $this->room, 'since' => 'yesterday-ish', 'since_id' => 'x']))->assertUnprocessable();
    }
}
