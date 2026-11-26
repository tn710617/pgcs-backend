<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100)->comment('裝置名稱');
            $table->text('credential_id')->comment('base64url');
            $table->char('credential_hash', 64)->unique()->comment('credential_id 的 sha256,用來查詢');
            $table->text('public_key')->comment('PEM');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->dateTime('last_used_at')->nullable()->comment('最後使用時間');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
