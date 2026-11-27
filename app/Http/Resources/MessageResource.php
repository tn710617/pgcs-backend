<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Message */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type(),
            'message_content' => $this->message_content,
            'file' => $this->isFile() ? [
                'name' => $this->file_name,
                'size' => $this->file_size,
                'mime' => $this->file_mime,
                'is_image' => $this->isImage(),
                // 網站自己的網址,經前端代轉,瀏覽器才帶得上登入 cookie(03vsz)
                'url' => "/api/messages/{$this->id}/file",
            ] : null,
            'user_id' => $this->user_id,
            // 帶時區,前端不必猜後端設的是哪一區(票 06vsz)
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
