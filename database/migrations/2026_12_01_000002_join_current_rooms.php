<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 上線那一刻,每個帳號目前所在的房轉成已加入(決策 13vsz-8a):加入時間是現在,
 * 已讀位置是房裡目前最後一則,所以未讀從 0 開始。密碼成員名單不動。
 * 指著已經不存在的房的帳號不轉。用 insertOrIgnore:已經有的跳過、不改,重跑也安全。
 * 怎麼核對與退版見 deployment/README.md 第 6 節。
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = DB::table('users')
            ->join('message_rooms', 'message_rooms.id', '=', 'users.current_room_id')
            ->orderBy('users.id')
            ->get(['users.id as user_id', 'message_rooms.id as room_id']);
        $now = now();

        foreach ($accounts->groupBy('room_id') as $roomId => $inRoom) {
            $latest = DB::table('messages')->where('message_room_id', $roomId)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->first(['id', 'created_at']);

            DB::table('joined_rooms')->insertOrIgnore($inRoom->map(fn ($row) => [
                'user_id' => $row->user_id,
                'message_room_id' => $roomId,
                'joined_at' => $now,
                'last_read_at' => $latest?->created_at,
                'last_read_id' => $latest?->id,
            ])->all());
        }
    }

    public function down(): void
    {
        // 紀錄由上一支 migration 的 down 整張拿掉;users.current_room_id 從頭到尾沒有動過
    }
};
