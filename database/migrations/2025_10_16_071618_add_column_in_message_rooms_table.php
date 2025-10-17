<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('message_rooms', function (Blueprint $table) {
            $table->unsignedMediumInteger('user_count')->default(0)->after('room_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('message_rooms', function (Blueprint $table) {
            $table->dropColumn('user_count');
        });
    }
};
