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

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'current_room_id' => MessageRoom::factory()->create()->id,
        ]);
        $this->actingAs($this->user);
    }

    /** 照給的建立時間建幾則;同一個時間的幾則照建立順序(ULID 由小到大) */
    private function seedMessages(array $createdAts, ?string $roomId = null): array
    {
        $texts = [];
        foreach ($createdAts as $at) {
            $text = 'm'.str_pad((string) Message::count(), 3, '0', STR_PAD_LEFT);
            Message::factory()->create([
                'message_room_id' => $roomId ?? $this->user->current_room_id,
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
        return $this->getJson(route('messages.index', array_filter(['before' => $before])))->assertOk();
    }

    public function test_the_list_is_oldest_first_so_the_newest_is_at_the_bottom(): void
    {
        foreach (['first', 'second', 'third'] as $text) {
            $this->postJson(route('messages.store'), ['message_content' => $text])->assertCreated();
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
            $this->postJson(route('messages.store'), ['message_content' => $text])->assertCreated();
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
}
