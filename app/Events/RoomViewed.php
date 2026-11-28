<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 這個帳號有一台正看著某間房:送到帳號自己的頻道,其他台收到就把那間房的未讀數歸零(決策 9vsz-5b)。
 * `viewer` 是回報那一個分頁自己取的代號,讓它認得出這是自己發的、不當成「別台在看」。
 */
class RoomViewed implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(
        public readonly string $userId,
        public readonly string $roomId,
        public readonly string $viewer,
    ) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->userId)];
    }

    /** @return array{room_id: string, viewer: string} */
    public function broadcastWith(): array
    {
        return ['room_id' => $this->roomId, 'viewer' => $this->viewer];
    }
}
