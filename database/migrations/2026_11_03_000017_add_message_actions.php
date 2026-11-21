<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('reply_to_id')
                ->nullable()
                ->after('user_id')
                ->constrained('messages')
                ->nullOnDelete();
            $table->softDeletes();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('pinned_message_id')->nullable()->after('last_message_at');
            $table->timestamp('pinned_at')->nullable()->after('pinned_message_id');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['pinned_message_id', 'pinned_at']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reply_to_id');
            $table->dropSoftDeletes();
        });
    }
};
