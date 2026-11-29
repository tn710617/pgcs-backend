<?php

namespace App\Http\Controllers;

use App\Events\RoomViewed;
use App\Models\RoomView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * 分頁在前景且停在房間時定期回報「還在看」(決策 9vsz-4a),離開的那一刻回報「離開了」(11vsz-2c)。
 * 記下時間給推送前判斷,並告訴同帳號其他台這間房已看過(9vsz-5b)。
 */
class RoomViewController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'room_id' => ['required', 'string'],
            'viewer' => ['required', 'string', 'max:64'],
        ]);

        $user = Auth::user();
        // 帳號已在別台換了房,這一台還停在舊房間:不算正看著現在那間
        abort_unless($user->current_room_id === $data['room_id'], 403);

        RoomView::record($user->id, $data['room_id'], $data['viewer']);
        broadcast(new RoomViewed($user->id, $data['room_id'], $data['viewer']));

        return response()->noContent();
    }

    /** 帳號已在別台換了房也照收:清的是這一台在舊房間那一筆(11vsz-2e) */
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
