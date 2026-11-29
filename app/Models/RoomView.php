<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 某個帳號的某一台(分頁)最後一次回報正看著某間房的時間;每一台各一筆(決策 9vsz-4a、11vsz-2e)。
 */
class RoomView extends Model
{
    /** 沒說離開的那一台,最後一次回報之後這麼久都沒再報,就當作已經離開(9vsz-4a、11vsz-2d 的「一分鐘」) */
    public const FRESH_FOR_SECONDS = 60;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = ['user_id', 'message_room_id', 'viewer', 'last_viewed_at'];

    protected function casts(): array
    {
        return ['last_viewed_at' => 'datetime'];
    }

    public static function record(string $userId, string $roomId, string $viewer): void
    {
        $now = Carbon::now();
        // 關掉、當機而沒說離開的分頁,每次載入都換一個代號:不清就一直留著(11vsz-2d)
        static::query()->where('user_id', $userId)
            ->where('last_viewed_at', '<', $now->copy()->subSeconds(self::FRESH_FOR_SECONDS))
            ->delete();
        static::query()->upsert(
            [['user_id' => $userId, 'message_room_id' => $roomId, 'viewer' => $viewer, 'last_viewed_at' => $now]],
            ['user_id', 'message_room_id', 'viewer'],
            ['last_viewed_at'],
        );
    }

    /** 這一台離開了這間房:只清它自己那一筆,同帳號其他台的照舊(11vsz-2c、2e) */
    public static function forget(string $userId, string $roomId, string $viewer): void
    {
        static::query()->where('user_id', $userId)
            ->where('message_room_id', $roomId)
            ->where('viewer', $viewer)
            ->delete();
    }

    /** 有任何一台一分鐘內回報過正看著這間房、且還沒說離開的帳號 */
    public function scopeFreshIn(Builder $query, string $roomId): Builder
    {
        return $query->where('message_room_id', $roomId)
            ->where('last_viewed_at', '>=', Carbon::now()->subSeconds(self::FRESH_FOR_SECONDS));
    }
}
