<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccountHelpers;
use Tests\TestCase;

/**
 * 檔案用一般連結(網址列、<a download>、<img src>)取得;登入檢查沿用 03vsz 的 session cookie(決策 2vsz-2k)。
 */
class FileDownloadTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
        $this->useDatabaseSessions();

        $this->actAsOwnerInBrowser();
        $roomId = $this->browserJson('POST', '/api/joined-rooms', ['room_name' => '書房', 'create' => true])->assertOk()->json('data.id');

        $owner = User::sole();
        $path = Storage::disk('uploads')->putFileAs($roomId, UploadedFile::fake()->createWithContent('x', 'hello'), 'stored-name');
        $this->message = Message::create([
            'message_room_id' => $roomId,
            'user_id' => $owner->id,
            'file_path' => $path,
            'file_name' => '會議 紀錄.txt',
            'file_size' => 5,
            'file_mime' => 'text/plain',
        ]);
    }

    public function test_a_logged_in_member_gets_the_file_with_its_original_name_through_a_plain_link(): void
    {
        $response = $this->browserOpen("/api/messages/{$this->message->id}/file");

        $response->assertOk();
        $this->assertSame('hello', $response->streamedContent());
        $disposition = $response->headers->get('Content-Disposition');
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('會議 紀錄.txt'), $disposition);
    }

    public function test_without_login_it_is_401(): void
    {
        $this->browserOpen("/api/messages/{$this->message->id}/file", withCookies: false)->assertUnauthorized();
    }

    public function test_having_also_joined_another_room_does_not_stop_the_download_but_leaving_this_one_does(): void
    {
        $this->browserJson('POST', '/api/joined-rooms', ['room_name' => '別間', 'create' => true])->assertOk();
        $this->browserOpen("/api/messages/{$this->message->id}/file")->assertOk();

        $this->browserJson('DELETE', "/api/joined-rooms/{$this->message->message_room_id}")->assertNoContent();

        $this->browserOpen("/api/messages/{$this->message->id}/file")->assertNotFound();
    }

    public function test_a_text_message_has_no_file_to_fetch(): void
    {
        $text = Message::create([
            'message_room_id' => $this->message->message_room_id,
            'user_id' => $this->message->user_id,
            'message_content' => 'hi',
        ]);

        $this->browserOpen("/api/messages/{$text->id}/file")->assertNotFound();
    }

    public function test_the_uploads_folder_is_not_reachable_as_a_public_path(): void
    {
        $this->assertStringStartsNotWith(public_path(), Storage::disk('uploads')->path(''));
        $this->assertFileDoesNotExist(public_path('storage'));
    }
}
