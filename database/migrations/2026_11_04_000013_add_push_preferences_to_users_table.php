<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('push_notifications')->default(true)->after('read_receipts');
            $table->boolean('push_previews')->default(true)->after('push_notifications');
        });

        Schema::table('device_tokens', function (Blueprint $table) {
            $table->timestamp('last_sent_at')->nullable()->after('last_used_at');
            $table->timestamp('last_error_at')->nullable()->after('last_sent_at');
            $table->string('last_error', 255)->nullable()->after('last_error_at');
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->dropColumn(['last_sent_at', 'last_error_at', 'last_error']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['push_notifications', 'push_previews']);
        });
    }
};
