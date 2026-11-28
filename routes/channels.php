<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// 房間的即時頻道:只讓已登入(session cookie)且目前在這間房的人訂閱
Broadcast::channel('messageRooms.{messageRoomId}', function (User $user, string $messageRoomId) {
    return $user->current_room_id === $messageRoomId;
});

// 帳號自己的頻道:同帳號的其他台在這裡得知「某間房已看過」(決策 9vsz-5b),只有本人訂得到
Broadcast::channel('users.{userId}', function (User $user, string $userId) {
    return $user->id === $userId;
});
