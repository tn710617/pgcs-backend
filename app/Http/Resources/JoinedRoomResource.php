<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 已加入的一間房;`joined_users_count` 與 `unread_count` 由 JoinedRoomController::joinedRooms() 備好。
 *
 * @mixin \App\Models\MessageRoom
 */
class JoinedRoomResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'room_name' => $this->room_name,
            // 加入後還沒離開的帳號數(決策 13vsz-2j)
            'user_count' => $this->joined_users_count,
            // 前端拿它判斷要不要閒置上鎖(決策 7vsz-4e、7vsz-5f);密碼本身不送
            'has_password' => $this->hasPassword(),
            'unread_count' => $this->unread_count,
            // 「最近有新內容的那間」照它排;還沒有內容的房以開房時間算(決策 13vsz-2g)
            'last_activity_at' => ($this->last_message_at ?? $this->created_at)->toIso8601String(),
        ];
    }
}
