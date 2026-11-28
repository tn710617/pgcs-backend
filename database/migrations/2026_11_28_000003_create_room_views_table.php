<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 每個帳號在每間房最後一次回報「正看著」的時間(決策 9vsz-4a):同帳號幾台一起看,記的是最近那一次。
 * 兩個外鍵都 cascade:房間到期被刪、擁有者移除受邀者,紀錄跟著刪。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_views', function (Blueprint $table) {
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_room_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_viewed_at')->comment('這個帳號任一台最後一次回報正看著這間房的時間');
            $table->primary(['user_id', 'message_room_id']);
            $table->index(['message_room_id', 'last_viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_views');
    }
};
