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
        $this->browserJson('POST', '/api/message-rooms/create-or-enter', ['room_name' => '書房', 'create' => true])->assertNoContent();

        $owner = User::sole();
        $path = Storage::disk('uploads')->putFileAs($owner->current_room_id, UploadedFile::fake()->createWithContent('x', 'hello'), 'stored-name');
        $this->message = Message::create([
            'message_room_id' => $owner->current_room_id,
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

    public function test_someone_logged_in_but_not_in_that_room_gets_403(): void
    {
        $this->browserJson('POST', '/api/message-rooms/create-or-enter', ['room_name' => '別間', 'create' => true])->assertNoContent();

        $this->browserOpen("/api/messages/{$this->message->id}/file")->assertForbidden();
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
