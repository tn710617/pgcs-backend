<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 每一台(分頁)各記一筆最後一次回報「正看著」的時間,一台離開只清自己那一筆(決策 11vsz-2e)。
 * 整張重建:裡面的紀錄最多活一分鐘,丟掉等於每一台晚一次回報(11vsz-2d)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('room_views');
        Schema::create('room_views', function (Blueprint $table) {
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_room_id')->constrained()->cascadeOnDelete();
            $table->string('viewer', 64)->comment('回報的那一個分頁自己取的代號');
            $table->timestamp('last_viewed_at')->comment('這一個分頁最後一次回報正看著這間房的時間');
            $table->primary(['user_id', 'message_room_id', 'viewer']);
            $table->index(['message_room_id', 'last_viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_views');
        Schema::create('room_views', function (Blueprint $table) {
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_room_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_viewed_at')->comment('這個帳號任一台最後一次回報正看著這間房的時間');
            $table->primary(['user_id', 'message_room_id']);
            $table->index(['message_room_id', 'last_viewed_at']);
        });
    }
};
