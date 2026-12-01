<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 這個帳號離開了某間房:送到帳號自己的頻道,其他正看著那間的畫面停在提示(決策 13vsz-3a)。
 * `viewer` 是按「離開」的那個分頁的代號,它自己收到時不當成「在別處離開」。
 */
class RoomLeft implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(
        public readonly string $userId,
        public readonly string $roomId,
        public readonly ?string $viewer,
    ) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->userId)];
    }

    /** @return array{room_id: string, viewer: ?string} */
    public function broadcastWith(): array
    {
        return ['room_id' => $this->roomId, 'viewer' => $this->viewer];
    }
}
