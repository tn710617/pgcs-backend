<?php

namespace Tests\Feature;

use App\Events\MessageDeleted;
use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 收發都指明房間、由網站確認已加入;在一間送出的內容只進那一間(決策 13vsz-2b、3a、3b)。
 * 沒指明房間的舊畫面:送不進任何一間,也動不到已加入的紀錄與已讀位置(13vsz-8b)。
 */
class RoomScopedAccessTest extends TestCase
{
    use RefreshDatabase;

    private MessageRoom $a;

    private MessageRoom $b;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
        $this->a = MessageRoom::factory()->create(['room_name' => 'A']);
        $this->b = MessageRoom::factory()->create(['room_name' => 'B']);
        // 舊欄位刻意指著 B:新版不准照它決定任何事
        $this->user = User::factory()->joined($this->a, $this->b)->create(['current_room_id' => $this->b->id]);
        $this->actingAs($this->user);
    }

    private function send(string $roomId, string $text): TestResponse
    {
        return $this->postJson(route('rooms.messages.store', $roomId), ['message_content' => $text]);
    }

    private function upload(string $roomId, string $name): TestResponse
    {
        return $this->post(route('rooms.messages.store', $roomId),
            ['file' => UploadedFile::fake()->create($name, 1)], ['Accept' => 'application/json']);
    }

    private function list(string $roomId): TestResponse
    {
        return $this->getJson(route('rooms.messages.index', $roomId));
    }

    public function test_text_and_files_sent_in_one_room_only_appear_in_that_room(): void
    {
        $this->send($this->a->id, '給 A 的')->assertCreated();
        $this->upload($this->a->id, 'a.pdf')->assertCreated();
        $this->send($this->b->id, '給 B 的')->assertCreated();

        $this->assertSame(['給 A 的', null], $this->list($this->a->id)->assertOk()->collect('data')->pluck('message_content')->all());
        $this->assertSame(['給 B 的'], $this->list($this->b->id)->assertOk()->collect('data')->pluck('message_content')->all());
    }

    public function test_files_can_be_downloaded_from_every_joined_room(): void
    {
        foreach ([$this->a, $this->b] as $room) {
            $this->upload($room->id, "{$room->room_name}.txt")->assertCreated();
            $url = $this->list($room->id)->json('data.0.file.url');

            $this->get($url)->assertOk();
        }
    }

    public function test_deleting_tells_the_room_the_message_was_in(): void
    {
        $this->send($this->a->id, '要刪的')->assertCreated();
        Event::fake([MessageDeleted::class]);

        $this->deleteJson(route('messages.destroy', Message::sole()))->assertNoContent();

        Event::assertDispatched(MessageDeleted::class, fn (MessageDeleted $event) => array_map(
            fn ($channel) => $channel->name, $event->broadcastOn()
        ) === ["private-messageRooms.{$this->a->id}"]);
    }

    /** @return array<string, array{string}> */
    public static function unavailableRooms(): array
    {
        return ['沒加入過' => ['never'], '已離開' => ['left'], '已刪除' => ['deleted']];
    }

    #[DataProvider('unavailableRooms')]
    public function test_every_operation_on_a_room_the_account_is_not_in_is_refused_and_nothing_lands_anywhere(string $case): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);

        $room = MessageRoom::factory()->create(['last_message_at' => now()]);
        $author = $case === 'never' ? User::factory()->create() : $this->user;
        Storage::disk('uploads')->put("{$room->id}/f", 'x');
        $file = Message::create([
            'message_room_id' => $room->id, 'user_id' => $this->user->id,
            'file_path' => "{$room->id}/f", 'file_name' => 'f', 'file_size' => 1, 'file_mime' => 'text/plain',
        ]);

        // 下面的廣播走 null,只有頻道授權要真的 reverb 驅動
        config(['broadcasting.default' => 'null']);
        if ($case !== 'never') {
            $this->actingAs($author)->postJson(route('joined-rooms.store'), ['room_name' => $room->room_name])->assertOk();
        }
        if ($case === 'left') {
            $this->deleteJson(route('joined-rooms.destroy', $room->id))->assertNoContent();
        }
        if ($case === 'deleted') {
            MessageRoom::whereKey($room->id)->update(['last_message_at' => now()->subDays(31)]);
            $this->artisan('model:prune', ['--model' => [MessageRoom::class]])->assertSuccessful();
            $this->assertModelMissing($file);
        }
        $before = Message::count();
        $this->actingAs($this->user);

        $refused = fn (TestResponse $response) => $response->assertNotFound()->assertJsonPath('reason', 'room_not_joined');
        $refused($this->list($room->id));
        $refused($this->send($room->id, '不該進任何一間'));
        $refused($this->upload($room->id, '不該進任何一間.pdf'));
        $refused($this->postJson(route('room-views.store'), ['room_id' => $room->id, 'viewer' => 'tab', 'last_message_id' => null]));
        if ($case !== 'deleted') {
            $refused($this->getJson(route('messages.file', $file)));
            $refused($this->deleteJson(route('messages.destroy', $file)));
        }

        config(['broadcasting.default' => 'reverb']);
        $this->app->make(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');
        $subscribe = fn (string $roomId) => $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678', 'channel_name' => "private-messageRooms.{$roomId}",
        ]);
        $subscribe($room->id)->assertForbidden();
        $subscribe($this->a->id)->assertOk();
        $subscribe($this->b->id)->assertOk();

        $this->assertSame($before, Message::count());
        $this->assertSame([], Storage::disk('uploads')->allFiles($this->a->id));
        $this->assertSame([], Storage::disk('uploads')->allFiles($this->b->id));
        $this->assertCount($case === 'deleted' ? 0 : 1, Storage::disk('uploads')->allFiles($room->id), '被拒的檔案沒有留在磁碟上');
    }

    /** 離開與送出撞在一起:一開始檢查過了、寫進去之前才離開,也不能再寫進去 */
    public function test_content_still_being_stored_when_the_account_leaves_is_refused_and_its_file_removed(): void
    {
        // 算全站用量的那一刻:第一次檢查已經過了,檔案與內容都還沒寫
        DB::listen(function ($query) {
            if (preg_match('/sum\(\W?file_size\W?\)/', $query->sql)) {
                DB::table('joined_rooms')->where('user_id', $this->user->id)->where('message_room_id', $this->a->id)->delete();
            }
        });

        $this->upload($this->a->id, 'slow.bin')->assertNotFound()->assertJsonPath('reason', 'room_not_joined');

        $this->assertSame(0, Message::count());
        $this->assertSame([], Storage::disk('uploads')->allFiles());
    }

    /** 房間正在被到期清除、內容還在一則一則刪的時候,新的內容也進不去 */
    public function test_content_arriving_while_the_room_is_being_deleted_is_refused(): void
    {
        $this->send($this->a->id, '舊的')->assertCreated();
        MessageRoom::whereKey($this->a->id)->update(['last_message_at' => now()->subDays(31)]);
        $late = null;
        Message::deleted(function () use (&$late) {
            $late ??= $this->send($this->a->id, '刪到一半才到的');
        });

        $this->artisan('model:prune', ['--model' => [MessageRoom::class]])->assertSuccessful();

        $late->assertNotFound()->assertJsonPath('reason', 'room_not_joined');
        $this->assertSame(0, Message::count());
    }

    // ── 舊畫面(13vsz-8b)────────────────────────────────

    public function test_content_from_an_old_page_without_a_room_is_refused_with_something_other_than_403(): void
    {
        $text = $this->postJson('/api/messages', ['message_content' => '舊畫面送的']);
        $file = $this->post('/api/messages', ['file' => UploadedFile::fake()->create('old.pdf', 1)], ['Accept' => 'application/json']);

        foreach ([$text, $file] as $response) {
            $this->assertTrue($response->isClientError());
            $this->assertNotSame(403, $response->status());
        }
        $this->assertSame(0, Message::count());
        $this->assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_an_old_pages_other_requests_change_neither_the_joined_rooms_nor_the_read_positions(): void
    {
        $mate = User::factory()->joined($this->b)->create();
        $this->actingAs($mate)->postJson(route('rooms.messages.store', $this->b->id), ['message_content' => '還沒看'])->assertCreated();
        MessageRoom::factory()->create(['room_name' => 'C']);
        $this->actingAs($this->user);
        $snapshot = fn () => DB::table('joined_rooms')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $before = $snapshot();

        $responses = [
            $this->getJson('/api/messages'),
            $this->postJson('/api/message-rooms/create-or-enter', ['room_name' => 'C']),
            $this->postJson('/api/message-rooms/create-or-enter', ['room_name' => 'D', 'create' => true]),
            $this->postJson('/api/message-rooms/leave'),
            $this->postJson('/api/room-views', ['room_id' => $this->b->id, 'viewer' => 'old-tab']),
        ];

        foreach ($responses as $response) {
            $this->assertTrue($response->isClientError());
            $this->assertNotSame(403, $response->status());
        }
        $this->postJson('/api/room-views/leave', ['room_id' => $this->b->id, 'viewer' => 'old-tab'])->assertNoContent();
        $this->assertSame($before, $snapshot());
        $this->assertDatabaseMissing('message_rooms', ['room_name' => 'D']);
        // 舊畫面讀不到新內容,不能讓它把這個帳號的推送壓掉
        $this->assertDatabaseCount('room_views', 0);
    }

    /** 舊畫面 30 秒內重查自己:還看得到原本那間,打到一半的字才複製得出來 */
    public function test_an_old_page_still_gets_the_room_it_was_showing_until_the_account_leaves_it(): void
    {
        $this->getJson(route('users.auth.get-self'))->assertOk()->assertJsonPath('data.current_room.id', $this->b->id);

        $this->deleteJson(route('joined-rooms.destroy', $this->a->id))->assertNoContent();
        $this->getJson(route('users.auth.get-self'))->assertOk()->assertJsonPath('data.current_room.id', $this->b->id);

        $this->deleteJson(route('joined-rooms.destroy', $this->b->id))->assertNoContent();
        // actingAs 的帳號留在記憶體裡,真的請求每次都重讀
        $this->actingAs($this->user->fresh())->getJson(route('users.auth.get-self'))->assertOk()->assertJsonPath('data.current_room', null);
    }
}
