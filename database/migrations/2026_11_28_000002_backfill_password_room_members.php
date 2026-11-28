<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 上線那一刻,每間有密碼的房「目前在房裡的帳號」都算成員(決策 7vsz-4d)。
 * 用 insertOrIgnore:已在名單裡的跳過,重跑也安全。
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('users')
            ->join('message_rooms', 'message_rooms.id', '=', 'users.current_room_id')
            ->whereNotNull('message_rooms.password')
            ->get(['users.current_room_id as message_room_id', 'users.id as user_id'])
            ->map(fn ($row) => ['message_room_id' => $row->message_room_id, 'user_id' => $row->user_id, 'created_at' => now()])
            ->all();

        DB::table('message_room_members')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        // 名單表由上一支 migration 的 down 整張拿掉
    }
};
