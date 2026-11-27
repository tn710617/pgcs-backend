<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 每台開過通知的裝置一列(決策 6vsz-2c)。帳號刪掉時跟著外鍵一起刪 —— 移除受邀者就停收(6vsz-2k)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->text('endpoint')->comment('瀏覽器推送服務給的網址');
            $table->char('endpoint_hash', 64)->unique()->comment('endpoint 的 sha256:同一台只有一列');
            $table->string('p256dh')->comment('裝置的公鑰,加密推送用');
            $table->string('auth')->comment('裝置的驗證密鑰,加密推送用');
            $table->char('session_hash', 64)->nullable()->index()->comment('登記時那個登入 session 的 sha256:在這台登出就刪這一列');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
    }
};
