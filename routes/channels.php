<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// 房間的即時頻道:只讓已登入(session cookie)且目前在這間房的人訂閱
Broadcast::channel('messageRooms.{messageRoomId}', function (User $user, string $messageRoomId) {
    return $user->current_room_id === $messageRoomId;
});
