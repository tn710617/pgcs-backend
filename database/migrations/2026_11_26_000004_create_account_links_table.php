<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 邀請連結與重新綁定連結:一次性、七天失效、可作廢(決策 2vsz-2d、2vsz-2e、2vsz-2f)。
 * 只存 token 的雜湊,連結本身只在產生的那一刻給擁有者看一次。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_links', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('type', 16)->comment('invite 或 rebind');
            $table->char('token_hash', 64)->unique();
            $table->string('note')->nullable()->comment('邀請的備註');
            $table->foreignUlid('user_id')->nullable()->constrained()->cascadeOnDelete()->comment('重新綁定的對象');
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_links');
    }
};
