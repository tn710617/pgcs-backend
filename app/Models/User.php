<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * 兩種人:擁有者(環境設定裡的 email + 密碼,或 passkey)與受邀者(只用 passkey)。
 * 帳號表沒有密碼欄 —— 見 2026_11_26_000002 那支 migration。
 */
class User extends Authenticatable
{
    use HasFactory, HasUlids;

    public const ROLE_OWNER = 'owner';

    public const ROLE_INVITEE = 'invitee';

    protected $fillable = [
        'id',
        'role',
        'display_name',
        'email',
        'note',
        'current_room_id',
        'last_seen_at',
    ];


    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    /** 這張表沒有 remember_token 欄;不提供「記住我」 */
    public function getRememberTokenName()
    {
        return '';
    }

    /**
     * Relations
     */
    public function currentMessageRoom(): BelongsTo
    {
        return $this->belongsTo(MessageRoom::class, 'current_room_id');
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class);
    }
}
