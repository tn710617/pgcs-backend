<?php

namespace App\Models;

use App\Exceptions\RoomNotJoined;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * 某個帳號已加入某間房,以及他在那間看到哪裡(決策 13vsz-2a、7a)。
 * 進房就有這一列,按「離開」、房間被刪或帳號被移除才沒有;收發、推送、人數都只看它。
 */
class JoinedRoom extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'message_room_id', 'joined_at', 'last_read_at', 'last_read_id'];

    /**
     * 加入;已經加入就什麼都不動(順序與已讀位置照舊)。
     * 已讀位置從房裡目前最後一則開始,所以加入前的內容不算未讀(13vsz-7a)。
     */
    public static function join(string $userId, string $roomId): void
    {
        $latest = Message::query()->where('message_room_id', $roomId)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first(['id', 'created_at']);

        static::query()->insertOrIgnore([
            'user_id' => $userId,
            'message_room_id' => $roomId,
            'joined_at' => now(),
            'last_read_at' => $latest?->created_at,
            'last_read_id' => $latest?->id,
        ]);
    }

    public function scopeOf(Builder $query, string $userId, string $roomId): Builder
    {
        return $query->where('user_id', $userId)->where('message_room_id', $roomId);
    }

    /** 這個帳號沒加入這間房就丟 RoomNotJoined(13vsz-2b) */
    public static function mustInclude(string $userId, string $roomId): void
    {
        if (static::query()->of($userId, $roomId)->doesntExist()) {
            throw new RoomNotJoined;
        }
    }

    /**
     * 同上,而且鎖到交易結束:離開與刪房要等這一筆寫完才算完成,完成之後才到的就拒收(13vsz-3a、3b)。
     * 只能在交易裡叫。
     */
    public static function mustIncludeUntilCommit(string $userId, string $roomId): void
    {
        if (static::query()->of($userId, $roomId)->sharedLock()->first(['id']) === null) {
            throw new RoomNotJoined;
        }
    }

    /**
     * 把已讀位置推進到這一則(13vsz-7a)。那一則不在這間房、或已經被刪,就不動:
     * 位置只認網站自己記的建立時間,不收畫面報來的時間。比現在的位置舊也不動,所以不會倒退。
     */
    public static function markRead(string $userId, string $roomId, string $messageId): void
    {
        $message = Message::query()->where('message_room_id', $roomId)->find($messageId, ['id', 'created_at']);
        if ($message === null) {
            return;
        }

        static::query()->of($userId, $roomId)
            ->where(fn (Builder $q) => $q->whereNull('last_read_id')
                ->orWhere('last_read_at', '<', $message->created_at)
                ->orWhere(fn (Builder $q) => $q->where('last_read_at', $message->created_at)
                    ->where('last_read_id', '<', $message->id)))
            ->update(['last_read_at' => $message->created_at, 'last_read_id' => $message->id]);
    }

    /**
     * 每一列接上那間房還沒看的內容:別人傳的、排在已讀位置之後的。
     * 已刪除與到期清掉的內容整列不在了,自然不算。一次查完所有房間(13vsz-2i),要數的人自己加 groupBy 與 count。
     */
    public function scopeLeftJoinUnread(Builder $query): Builder
    {
        return $query->leftJoin('messages', function (JoinClause $join) {
            $join->on('messages.message_room_id', '=', 'joined_rooms.message_room_id')
                ->on('messages.user_id', '!=', 'joined_rooms.user_id')
                ->where(fn (JoinClause $q) => $q->whereNull('joined_rooms.last_read_id')
                    ->orOn('messages.created_at', '>', 'joined_rooms.last_read_at')
                    ->orWhere(fn (JoinClause $q) => $q->on('messages.created_at', '=', 'joined_rooms.last_read_at')
                        ->on('messages.id', '>', 'joined_rooms.last_read_id')));
        });
    }

    /** @return array<string, int> 房間編號 → 這個帳號在那間的未讀數;每一間已加入的都在裡面 */
    public static function unreadByRoom(string $userId): array
    {
        return static::query()->leftJoinUnread()
            ->where('joined_rooms.user_id', $userId)
            ->groupBy('joined_rooms.message_room_id')
            ->selectRaw('joined_rooms.message_room_id as room_id, count(messages.id) as unread')
            ->pluck('unread', 'room_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, string>  $userIds
     * @return array<string, int> 帳號編號 → 所有已加入房間的未讀總數(13vsz-7b)
     */
    public static function unreadTotals(array $userIds): array
    {
        return static::query()->leftJoinUnread()
            ->whereIn('joined_rooms.user_id', $userIds)
            ->groupBy('joined_rooms.user_id')
            ->selectRaw('joined_rooms.user_id as account_id, count(messages.id) as unread')
            ->pluck('unread', 'account_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }
}
