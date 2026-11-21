<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('discoverable')->default(true)->after('avatar_url');
            $table->string('message_privacy', 16)->default('everyone')->after('discoverable');
            $table->string('call_privacy', 16)->default('everyone')->after('message_privacy');
            $table->string('last_seen_visibility', 16)->default('everyone')->after('call_privacy');
            $table->timestamp('deactivated_at')->nullable()->after('banned_at');
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn([
                'discoverable',
                'message_privacy',
                'call_privacy',
                'last_seen_visibility',
                'deactivated_at',
            ]);
        });
    }
};
