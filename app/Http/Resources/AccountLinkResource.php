<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountLinkResource extends JsonResource
{
    private ?string $token = null;

    /** 明文 token 只在產生的那一次回應裡出現 */
    public function withToken(string $token): static
    {
        $this->token = $token;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'note' => $this->note,
            'display_name' => $this->user?->display_name,
            'created_at' => $this->created_at?->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'token' => $this->when($this->token !== null, $this->token),
        ];
    }
}
