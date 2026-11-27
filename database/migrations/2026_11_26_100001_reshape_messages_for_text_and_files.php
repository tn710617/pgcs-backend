<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 內容改成「文字或檔案」(票 04vsz):
 * - 文字上限 50,000 字元,utf8mb4 一個字最多 4 位元組 ⇒ TEXT(64KB)放不下,用 MEDIUMTEXT;檔案那一則沒有文字。
 * - 拿掉寶可夢的結束時間(決策 2vsz-2l),列表改照建立時間排。
 * - 檔案:存在上傳磁碟上的路徑、原本的檔名、大小、類型。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['message_room_id', 'end_at']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('end_at');
            $table->mediumText('message_content')->nullable()->comment('文字內容;檔案那一則是 null')->change();
            $table->string('file_path')->nullable()->after('message_content')->comment('上傳磁碟上的路徑');
            $table->string('file_name')->nullable()->after('file_path')->comment('上傳時的檔名');
            $table->unsignedBigInteger('file_size')->nullable()->after('file_name')->comment('位元組');
            $table->string('file_mime')->nullable()->after('file_size');
            $table->index(['message_room_id', 'created_at']);
        });

        Schema::table('message_rooms', function (Blueprint $table) {
            $table->dateTime('last_message_at')->nullable()->after('user_count')->comment('最後一則內容的時間;30 天沒有新內容就刪房');
        });
    }

    public function down(): void
    {
        Schema::table('message_rooms', function (Blueprint $table) {
            $table->dropColumn('last_message_at');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['message_room_id', 'created_at']);
            $table->dropColumn(['file_path', 'file_name', 'file_size', 'file_mime']);
            $table->string('message_content')->comment('訊息內容')->change();
            $table->dateTime('end_at')->after('message_content')->nullable();
            $table->index(['message_room_id', 'end_at']);
        });
    }
};
