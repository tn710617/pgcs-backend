<?php

namespace App\Http\Controllers;

use App\Events\RoomViewed;
use App\Models\JoinedRoom;
use App\Models\RoomView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * 分頁在前景且停在房間時定期回報「還在看」(決策 9vsz-4a),離開的那一刻回報「離開了」(11vsz-2c)。
 * 記下時間給推送前判斷、把這間的已讀位置推進到畫面載入的最後一則,
 * 並告訴同帳號其他台是哪一間、還剩幾則未讀(13vsz-7a、7b)。
 */
class RoomViewController extends Controller
{
    /**
     * `last_message_id` 是畫面實際載入的最後一則,列表是空的就給 null:在它之後才進來的仍是未讀(13vsz-7a)。
     * 這一格一定要在:多房上線前的舊畫面不帶,它讀不到新內容,不能讓它壓掉整個帳號的推送(13vsz-8b)。
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'room_id' => ['required', 'string'],
            'viewer' => ['required', 'string', 'max:64'],
            'last_message_id' => ['present', 'nullable', 'string'],
        ]);

        $userId = Auth::id();
        JoinedRoom::mustInclude($userId, $data['room_id']);

        RoomView::record($userId, $data['room_id'], $data['viewer']);
        if ($data['last_message_id'] !== null) {
            JoinedRoom::markRead($userId, $data['room_id'], $data['last_message_id']);
        }

        $unread = JoinedRoom::unreadByRoom($userId)[$data['room_id']] ?? 0;
        broadcast(new RoomViewed($userId, $data['room_id'], $data['viewer'], $unread));

        return response()->json(['data' => ['room_id' => $data['room_id'], 'unread_count' => $unread]]);
    }

    /** 已經離開那間房也照收:清的只是這一台自己那一筆(11vsz-2e) */
    public function leave(Request $request)
    {
        $data = $request->validate([
            'room_id' => ['required', 'string'],
            'viewer' => ['required', 'string', 'max:64'],
        ]);

        RoomView::forget(Auth::id(), $data['room_id'], $data['viewer']);

        return response()->noContent();
    }
}
