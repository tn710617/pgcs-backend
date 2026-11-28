<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 有密碼的房的成員名單(決策 7vsz-4a):第一次打對密碼進房的帳號記一列,之後用 passkey 進房。
 * 兩個外鍵都 cascade:房間到期被刪(7vsz-4c)、擁有者移除受邀者,名單跟著刪。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_room_members', function (Blueprint $table) {
            $table->foreignUlid('message_room_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent()->comment('加入名單的時間');
            $table->primary(['message_room_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_room_members');
    }
};
