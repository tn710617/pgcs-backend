<?php

namespace App\Http\Controllers;

use App\Events\MessageCreated;
use App\Events\MessageDeleted;
use App\Http\Requests\MessageCreateRequest;
use App\Http\Resources\MessageCollection;
use App\Jobs\SendNewContentPush;
use App\Models\JoinedRoom;
use App\Models\Message;
use App\Models\MessageRoom;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * 各房的內容。每一個動作都照指明的房間(刪除與下載照那一則所在的房),由 JoinedRoom 確認這個帳號已加入;
 * 沒加入、已離開、已刪除一律丟 RoomNotJoined,不改送別間(決策 13vsz-2b、3a、3b)。
 */
class MessageController extends Controller
{
    public function destroy(Message $message)
    {
        $user = Auth::user();
        JoinedRoom::mustInclude($user->id, $message->message_room_id);

        if ($message->user()->isNot($user)) {
            abort(403);
        }

        $message->delete();

        broadcast(new MessageDeleted($message->message_room_id))->toOthers();

        return response()->noContent();
    }

    public function store(MessageCreateRequest $request, string $room)
    {
        $user = Auth::user();

        JoinedRoom::mustInclude($user->id, $room);

        $attributes = [
            'message_room_id' => $room,
            'user_id' => $user->id,
        ];

        if ($request->hasFile('file')) {
            $file = $request->file('file');

            // 全站總量滿了就暫停上傳,直到舊檔到期清出空間(決策 2vsz-2i)。
            // 兩個人同時上傳時兩邊都可能過這一關,最多多出一個檔的量;這裡不鎖。
            if (Message::storedFileBytes() + $file->getSize() > config('uploads.total_bytes')) {
                return response()->json([
                    'code' => 'storage_full',
                    'message' => '全站上傳空間已滿,舊檔到期清掉之後才能再上傳。',
                ], 507);
            }

            $attributes += [
                'file_path' => Storage::disk(config('uploads.disk'))->putFile($room, $file),
                'file_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'file_mime' => $this->mimeOf($file),
            ];
        } else {
            $attributes['message_content'] = $request->input('message_content');
        }

        try {
            $message = DB::transaction(function () use ($user, $room, $attributes) {
                JoinedRoom::mustIncludeUntilCommit($user->id, $room);
                $message = Message::create($attributes);
                MessageRoom::whereKey($room)->update(['last_message_at' => $message->created_at]);

                return $message;
            });
        } catch (Throwable $e) {
            // 沒有寫成一則內容,檔案就不能留在磁碟上:沒有紀錄指著它,到期清除找不到
            if (isset($attributes['file_path'])) {
                Storage::disk(config('uploads.disk'))->delete($attributes['file_path']);
            }
            throw $e;
        }

        // 即時頻道只負責讓開著的頁面重抓列表;通知只走網頁推送(決策 6vsz-2h)
        broadcast(new MessageCreated($message))->toOthers();
        SendNewContentPush::dispatch($message->message_room_id, $user->id);

        return response()->json('', 201);
    }

    public function index(Request $request, string $room)
    {
        JoinedRoom::mustInclude(Auth::id(), $room);

        if ($request->has('since')) {
            return $this->indexSince($request, $room);
        }

        // 一頁 20 則,由新往舊取;同一秒內的照 ULID(含毫秒時間)排。
        // 游標(`before`)記的是那一頁最舊一則的建立時間與 id,不回頭查那一則,所以它被刪了照樣能往前取。
        $page = Message::whereMessageRoomId($room)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(20, ['*'], 'before');

        // 回給前端的是舊的在上、新的在下(決策 5vsz-2a);meta.before 是 null ⇒ 沒有更早的了
        return MessageCollection::make($page->getCollection()->reverse()->values())
            ->additional(['meta' => ['before' => $page->nextCursor()?->encode()]]);
    }

    /**
     * 整份重抓用:從某一則(含)到最新的全部,舊的在上;meta.before 接得上往前取的那一頁。
     * 前端已往上載入好幾頁時,重抓一次拿回同一段,不必一頁一頁重要(票 06vsz)。
     * 起點用那一則的建立時間與 id 兩個值,不回頭查那一則,所以它被刪了照樣能用。
     */
    private function indexSince(Request $request, string $roomId)
    {
        $validated = $request->validate([
            'since' => ['required', 'date'],
            'since_id' => ['required', 'string'],
        ]);
        $since = Carbon::parse($validated['since'])->setTimezone(config('app.timezone'));
        $sinceId = $validated['since_id'];

        $messages = Message::whereMessageRoomId($roomId)
            ->where(fn ($q) => $q->where('created_at', '>', $since)
                ->orWhere(fn ($q) => $q->where('created_at', $since)->where('id', '>=', $sinceId)))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $hasOlder = Message::whereMessageRoomId($roomId)
            ->where(fn ($q) => $q->where('created_at', '<', $since)
                ->orWhere(fn ($q) => $q->where('created_at', $since)->where('id', '<', $sinceId)))
            ->exists();

        // 與 cursorPaginate 自己產的游標同一個形狀:指向起點那一則,往更早的方向取
        $before = $hasOlder
            ? (new Cursor(['created_at' => $since->toDateTimeString(), 'id' => $sinceId]))->encode()
            : null;

        return MessageCollection::make($messages)->additional(['meta' => ['before' => $before]]);
    }

    /**
     * 先照檔名的副檔名;沒有副檔名或認不得,才看檔案內容猜。
     * 只看內容會猜錯:一段全是中文的 .txt 被猜成 application/x-dosexec(2026-11-26 在瀏覽器上傳時量到)。
     */
    private function mimeOf(UploadedFile $file): string
    {
        $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        $byName = $extension === '' ? null : (MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null);

        return $byName ?? $file->getMimeType() ?? 'application/octet-stream';
    }

    /**
     * 用一般連結取檔(<a download>、<img src>、網址列),登入檢查是路由群組的 session cookie(03vsz);
     * 另外只給已加入那一則所在房間的人,與列表的規則相同(13vsz-2b)。
     */
    public function file(Message $message)
    {
        JoinedRoom::mustInclude(Auth::id(), $message->message_room_id);
        abort_unless($message->isFile(), 404);

        $disk = Storage::disk(config('uploads.disk'));
        abort_unless($disk->exists($message->file_path), 404);

        return $disk->download($message->file_path, $message->file_name, [
            'Content-Type' => $message->file_mime ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
