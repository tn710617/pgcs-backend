<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 一台裝置的網頁推送訂閱(決策 6vsz-2c:通知開關以裝置為單位)。
 */
class PushSubscription extends Model
{
    use HasUlids;

    protected $fillable = [
        'user_id',
        'endpoint',
        'endpoint_hash',
        'p256dh',
        'auth',
        'session_hash',
    ];

    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** session id 本身就是登入憑證,所以只存雜湊 */
    public static function hashSession(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
