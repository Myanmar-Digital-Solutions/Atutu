<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_notifications', function (Blueprint $table) {
            $table->string('dedupe_key', 64)->nullable()->after('data');

            // Rows written before this column existed keep a null key, which no
            // engine treats as a clash, so history never blocks a new delivery.
            $table->unique(['user_id', 'dedupe_key'], 'user_notifications_user_dedupe_unique');
        });
    }

    public function down(): void
    {
        Schema::table('user_notifications', function (Blueprint $table) {
            $table->dropUnique('user_notifications_user_dedupe_unique');
            $table->dropColumn('dedupe_key');
        });
    }
};
