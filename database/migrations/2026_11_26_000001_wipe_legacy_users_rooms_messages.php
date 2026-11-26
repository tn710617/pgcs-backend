<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 新版上線時清空舊資料:舊的匿名帳號、房間、訊息全部刪掉,從零開始(決策 2vsz-2g)。
 * 部署流程每次都跑 `migrate --force`,所以這一步在新版第一次部署時跑一次,之後不再跑。
 * 跑完的筆數由 tests/Feature/LegacyDataWipeTest.php 驗。
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['messages', 'message_rooms', 'users', 'sessions', 'personal_access_tokens'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    public function down(): void
    {
        // 刪掉的資料回不來
    }
};
