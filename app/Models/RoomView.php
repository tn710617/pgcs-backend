<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 某個帳號最後一次回報正看著某間房的時間(決策 9vsz-4a)。
 */
class RoomView extends Model
{
    /** 最後一次回報之後這麼久都沒再報,就當作已經離開(9vsz-4a 的「一分鐘」) */
    public const FRESH_FOR_SECONDS = 60;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = ['user_id', 'message_room_id', 'last_viewed_at'];

    protected function casts(): array
    {
        return ['last_viewed_at' => 'datetime'];
    }

    public static function record(string $userId, string $roomId): void
    {
        static::query()->upsert(
            [['user_id' => $userId, 'message_room_id' => $roomId, 'last_viewed_at' => Carbon::now()]],
            ['user_id', 'message_room_id'],
            ['last_viewed_at'],
        );
    }

    /** 一分鐘內回報過正看著這間房的帳號 */
    public function scopeFreshIn(Builder $query, string $roomId): Builder
    {
        return $query->where('message_room_id', $roomId)
            ->where('last_viewed_at', '>=', Carbon::now()->subSeconds(self::FRESH_FOR_SECONDS));
    }
}
