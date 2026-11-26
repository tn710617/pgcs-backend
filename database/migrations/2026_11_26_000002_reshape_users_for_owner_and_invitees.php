<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 帳號從「匿名、隨機名字」改成擁有者與受邀者兩種人(決策 2vsz-2c、2vsz-2d)。
 * 帳號表刻意沒有密碼欄:擁有者的密碼雜湊只在環境設定裡,受邀者只用 passkey。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['user_name']);
            $table->dropColumn('user_name');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 16)->after('id')->comment('owner 或 invitee');
            $table->string('display_name', 50)->after('role')->comment('顯示名稱');
            $table->string('email')->nullable()->unique()->after('display_name')->comment('只有擁有者有');
            $table->string('note')->nullable()->after('email')->comment('擁有者替受邀者寫的備註');
            $table->dateTime('last_seen_at')->nullable()->after('current_room_id')->comment('最後上線時間');
            $table->index('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropUnique(['email']);
            $table->dropColumn(['role', 'display_name', 'email', 'note', 'last_seen_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('user_name')->unique()->after('id')->comment('使用者名稱');
        });
    }
};
