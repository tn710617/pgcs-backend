<?php

use App\Models\JoinedRoom;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// 房間的即時頻道:只讓已登入(session cookie)且已加入這間房的人訂閱(決策 13vsz-2b)
Broadcast::channel('messageRooms.{messageRoomId}', function (User $user, string $messageRoomId) {
    return JoinedRoom::query()->of($user->id, $messageRoomId)->exists();
});

// 帳號自己的頻道:同帳號的其他畫面在這裡得知「哪一間已看過」(決策 13vsz-7b)與「哪一間已離開」(13vsz-3a),只有本人訂得到
Broadcast::channel('users.{userId}', function (User $user, string $userId) {
    return $user->id === $userId;
});
