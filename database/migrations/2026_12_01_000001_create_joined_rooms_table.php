<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 每個帳號已加入哪些房間、各看到哪裡(決策 13vsz-2a、7a)。
 * 與密碼成員名單 `message_room_members` 是兩回事:那一張離開後仍保留、也不含沒密碼的房(13vsz-2k)。
 * 流水號就是加入順序,離開後再加入是新的一列、排到最後(13vsz-2d)。
 * 兩個外鍵都 cascade:房間到期被刪、擁有者移除受邀者,紀錄跟著刪(13vsz-2j、3b)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('joined_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('message_room_id')->constrained()->cascadeOnDelete();
            $table->dateTime('joined_at');
            // 已讀位置記那一則的建立時間與 id(與列表同一個排序),不指向那一則:它被刪了位置還在
            $table->dateTime('last_read_at')->nullable()->comment('看到的最後一則的建立時間;null = 加入時房裡還沒有內容、之後也沒看過');
            $table->char('last_read_id', 26)->nullable()->comment('看到的最後一則的 id');
            $table->unique(['user_id', 'message_room_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('joined_rooms');
    }
};
