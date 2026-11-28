<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageRoomResource extends JsonResource
{

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'room_name' => $this->room_name,
            'user_count' => $this->user_count,
            // 前端拿它判斷要不要閒置上鎖(決策 7vsz-4e、7vsz-5f);密碼本身不送
            'has_password' => $this->hasPassword(),
        ];
    }
}
