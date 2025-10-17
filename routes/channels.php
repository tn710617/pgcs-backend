<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('messageRooms.{messageRoomId}', function (User $user, string $messageRoomId) {
    return $user->current_room_id === $messageRoomId;
}, ['guards' => ['simple']]);
