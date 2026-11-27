<?php

namespace Tests\Feature;

use App\Events\MessageCreated;
use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 房間裡分享文字與檔案(票 04vsz,決策 2vsz-2i、2vsz-2j、2vsz-2l)。
 */
class ContentSharingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');

        $this->user = User::factory()->create([
            'current_room_id' => MessageRoom::factory()->create()->id,
        ]);
        $this->actingAs($this->user);
    }

    private function upload(UploadedFile $file)
    {
        return $this->post(route('messages.store'), ['file' => $file], ['Accept' => 'application/json']);
    }

    public function test_a_file_of_exactly_50mb_with_any_extension_is_stored(): void
    {
        $file = UploadedFile::fake()->create('設計稿 v2.weird-ext', 50 * 1024);

        $this->upload($file)->assertCreated();

        $message = Message::sole();
        $this->assertSame('設計稿 v2.weird-ext', $message->file_name);
        $this->assertSame(50 * 1024 * 1024, $message->file_size);
        Storage::disk('uploads')->assertExists($message->file_path);
    }

    public function test_files_without_an_extension_or_with_an_executable_one_are_stored_too(): void
    {
        $this->upload(UploadedFile::fake()->create('Makefile', 1))->assertCreated();
        $this->upload(UploadedFile::fake()->create('setup.exe', 1))->assertCreated();

        $this->assertSame(['Makefile', 'setup.exe'], Message::orderBy('file_name')->pluck('file_name')->all());
    }

    public function test_a_file_over_50mb_is_rejected_and_nothing_is_kept(): void
    {
        $this->upload(UploadedFile::fake()->create('big.zip', 50 * 1024 + 1))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertSame(0, Message::count());
        $this->assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_when_the_site_total_is_full_uploads_are_refused_with_a_clear_error_until_old_files_are_pruned(): void
    {
        config(['uploads.total_bytes' => 300 * 1024]);

        $this->upload(UploadedFile::fake()->create('a.bin', 200))->assertCreated();

        $this->upload(UploadedFile::fake()->create('b.bin', 200))
            ->assertStatus(507)
            ->assertJsonPath('code', 'storage_full')
            ->assertJsonPath('message', fn ($m) => is_string($m) && $m !== '');
        $this->assertSame(1, Message::count());

        $this->travel(2)->days();
        $this->travel(1)->minutes();
        $this->artisan('model:prune')->assertSuccessful();

        $this->upload(UploadedFile::fake()->create('b.bin', 200))->assertCreated();
    }

    public function test_text_of_50000_characters_is_stored_whole_and_50001_is_rejected(): void
    {
        $text = Str::repeat('字', 49_999).'尾';

        $this->postJson(route('messages.store'), ['message_content' => $text])->assertCreated();

        $this->assertSame($text, Message::sole()->message_content);
        $this->assertSame($text, $this->getJson(route('messages.index'))->json('data.0.message_content'));

        $this->postJson(route('messages.store'), ['message_content' => $text.'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message_content');
        $this->assertSame(1, Message::count());
    }

    public function test_pokemon_fields_are_gone_from_what_is_stored_and_returned(): void
    {
        $this->postJson(route('messages.store'), [
            'message_content' => 'hello',
            'end_at' => '1112',
            'is_hatched' => true,
        ])->assertCreated();

        $this->assertArrayNotHasKey('end_at', Message::sole()->getAttributes());
        $item = $this->getJson(route('messages.index'))->json('data.0');
        $this->assertArrayNotHasKey('end_at', $item);
        $this->assertArrayNotHasKey('is_hatched', $item);
        $this->assertSame('text', $item['type']);
    }

    public function test_a_file_message_and_its_stored_file_are_gone_after_two_days_of_pruning(): void
    {
        $this->upload(UploadedFile::fake()->image('photo.png'))->assertCreated();
        $path = Message::sole()->file_path;
        Storage::disk('uploads')->assertExists($path);

        $this->travel(2)->days();
        $this->artisan('model:prune')->assertSuccessful();
        $this->assertSame(1, Message::count(), '還沒滿兩天不刪');

        $this->travel(1)->minutes();
        $this->artisan('model:prune')->assertSuccessful();

        $this->assertSame(0, Message::count());
        Storage::disk('uploads')->assertMissing($path);
    }

    public function test_deleting_a_file_message_by_hand_removes_the_stored_file(): void
    {
        $this->upload(UploadedFile::fake()->create('notes.txt', 1))->assertCreated();
        $message = Message::sole();

        $this->deleteJson(route('messages.destroy', $message))->assertNoContent();

        Storage::disk('uploads')->assertMissing($message->file_path);
    }

    public function test_sending_text_or_a_file_broadcasts_one_new_content_event_on_the_room_channel(): void
    {
        Event::fake([MessageCreated::class]);
        $roomChannel = (new PrivateChannel('messageRooms.'.$this->user->current_room_id))->name;

        $this->postJson(route('messages.store'), ['message_content' => 'hi'])->assertCreated();
        $this->upload(UploadedFile::fake()->create('a.pdf', 1))->assertCreated();

        Event::assertDispatchedTimes(MessageCreated::class, 2);
        Event::assertDispatched(MessageCreated::class, function (MessageCreated $event) use ($roomChannel) {
            $channels = array_map(fn ($c) => $c->name, $event->broadcastOn());

            return $channels === [$roomChannel];
        });
    }

    public function test_the_broadcast_payload_carries_a_short_preview_not_the_whole_text(): void
    {
        Event::fake([MessageCreated::class]);

        $this->postJson(route('messages.store'), ['message_content' => Str::repeat('a', 50_000)])->assertCreated();
        $this->upload(UploadedFile::fake()->create('報告.pdf', 1))->assertCreated();

        $payloads = [];
        Event::assertDispatched(MessageCreated::class, function (MessageCreated $event) use (&$payloads) {
            $payloads[] = $event->broadcastWith()['message'];

            return true;
        });

        $this->assertSame('text', $payloads[0]['type']);
        $this->assertLessThanOrEqual(200, mb_strlen($payloads[0]['preview']));
        $this->assertSame('file', $payloads[1]['type']);
        $this->assertSame('報告.pdf', $payloads[1]['preview']);
    }

    public function test_the_list_is_newest_first_by_creation_time(): void
    {
        foreach (['first', 'second', 'third'] as $text) {
            $this->postJson(route('messages.store'), ['message_content' => $text])->assertCreated();
            $this->travel(1)->seconds();
        }

        $this->assertSame(
            ['third', 'second', 'first'],
            $this->getJson(route('messages.index'))->collect('data')->pluck('message_content')->all(),
        );
    }

    public function test_messages_sent_within_the_same_second_still_list_newest_first(): void
    {
        $this->freezeSecond();
        foreach (['first', 'second', 'third'] as $text) {
            $this->postJson(route('messages.store'), ['message_content' => $text])->assertCreated();
        }

        $this->assertSame(
            ['third', 'second', 'first'],
            $this->getJson(route('messages.index'))->collect('data')->pluck('message_content')->all(),
        );
    }

    public function test_a_file_item_in_the_list_says_what_it_is_and_where_to_fetch_it(): void
    {
        $this->upload(UploadedFile::fake()->image('貓.jpg'))->assertCreated();
        $message = Message::sole();

        $item = $this->getJson(route('messages.index'))->json('data.0');

        $this->assertSame('file', $item['type']);
        $this->assertNull($item['message_content']);
        $this->assertSame('貓.jpg', $item['file']['name']);
        $this->assertTrue($item['file']['is_image']);
        $this->assertSame("/api/messages/{$message->id}/file", $item['file']['url']);
    }

    public function test_the_file_type_follows_the_file_name_and_falls_back_to_the_content(): void
    {
        // fake 檔的 getMimeType() 只看檔名,量不到「看內容」;兩案都用真的暫存檔
        $real = function (string $content, string $name): UploadedFile {
            $path = tempnam(sys_get_temp_dir(), 'up');
            file_put_contents($path, $content);

            return new UploadedFile($path, $name, null, null, true);
        };

        // 內容的開頭像 Windows 執行檔,只看內容會猜成 application/x-dosexec
        $this->upload($real("MZ\x90\x00".str_repeat('長', 100), '長文.txt'))->assertCreated();
        $this->upload($real("%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<<>>\nendobj\n", '無副檔名'))->assertCreated();

        $this->assertSame('text/plain', Message::where('file_name', '長文.txt')->value('file_mime'));
        $this->assertSame('application/pdf', Message::where('file_name', '無副檔名')->value('file_mime'));
    }

    public function test_sending_neither_text_nor_file_or_both_is_rejected(): void
    {
        $this->postJson(route('messages.store'), [])->assertUnprocessable();

        $this->post(route('messages.store'), [
            'message_content' => 'x',
            'file' => UploadedFile::fake()->create('a.txt', 1),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertSame(0, Message::count());
    }
}
