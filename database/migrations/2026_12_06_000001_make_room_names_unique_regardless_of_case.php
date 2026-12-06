<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 只差大小寫的兩間房不能並存,由資料庫擋(決策 15vsz-2d)。
 * MySQL 的預設排序規則本來就不分大小寫,原本的唯一索引已經擋住;PostgreSQL 分,改以小寫後的房名建唯一索引。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE message_rooms DROP CONSTRAINT message_rooms_room_name_unique');
        DB::statement('CREATE UNIQUE INDEX message_rooms_room_name_lower_unique ON message_rooms (lower(room_name))');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX message_rooms_room_name_lower_unique');
        DB::statement('ALTER TABLE message_rooms ADD CONSTRAINT message_rooms_room_name_unique UNIQUE (room_name)');
    }
};
