<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * 邀請連結(invite)、重新綁定連結(rebind)、自己加裝置的條碼(device)。一次性、可作廢;
 * 前兩種七天失效、由擁有者管理,device 十分鐘失效、由本人產生與取消,不列進管理頁(決策 9vsz-3b、9vsz-3c)。
 */
class AccountLink extends Model
{
    use HasUlids;

    public const TYPE_INVITE = 'invite';

    public const TYPE_REBIND = 'rebind';

    public const TYPE_DEVICE = 'device';

    /** 擁有者管理頁看得到、管得到的種類 */
    public const ADMIN_TYPES = [self::TYPE_INVITE, self::TYPE_REBIND];

    public const STATUS_USABLE = 'usable';

    public const STATUS_USED = 'used';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'type',
        'token_hash',
        'note',
        'user_id',
        'expires_at',
        'used_at',
        'revoked_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * 產生一條新連結;回傳 [連結, 明文 token]。明文只在這一刻存在,資料庫只存雜湊。
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: self, 1: string}
     */
    public static function issue(string $type, array $attributes = []): array
    {
        $token = Str::random(43);

        $link = static::create([
            ...$attributes,
            'type' => $type,
            'token_hash' => static::hashToken($token),
            'expires_at' => $type === self::TYPE_DEVICE
                ? now()->addMinutes(config('accounts.device_link_ttl_minutes'))
                : now()->addDays(config('accounts.link_ttl_days')),
        ]);

        return [$link, $token];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        return static::where('token_hash', static::hashToken($token))->first();
    }

    public function status(): string
    {
        return match (true) {
            $this->used_at !== null => self::STATUS_USED,
            $this->revoked_at !== null => self::STATUS_REVOKED,
            $this->expires_at->isPast() => self::STATUS_EXPIRED,
            default => self::STATUS_USABLE,
        };
    }

    public function isUsable(): bool
    {
        return $this->status() === self::STATUS_USABLE;
    }

    /** 還沒用掉、沒作廢、沒過期的 */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
