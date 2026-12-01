<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 只給多房上線前的舊畫面看它原本那間房(見 User::currentMessageRoom);新畫面用 JoinedRoomResource。
 *
 * @mixin \App\Models\MessageRoom
 */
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
            'user_count' => $this->joinedUsers()->count(),
            'has_password' => $this->hasPassword(),
        ];
    }
}
