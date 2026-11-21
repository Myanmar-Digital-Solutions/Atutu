<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('title', 120)->nullable()->after('type');
            $table->string('description', 255)->nullable()->after('title');
            $table->string('avatar_url', 2048)->nullable()->after('description');
        });

        Schema::table('conversation_user', function (Blueprint $table) {
            $table->string('role', 16)->default('member')->after('user_id');
            $table->timestamp('muted_until')->nullable()->after('last_read_message_id');
            $table->timestamp('archived_at')->nullable()->after('muted_until');
            $table->timestamp('pinned_at')->nullable()->after('archived_at');
            $table->text('draft')->nullable()->after('pinned_at');
            $table->timestamp('draft_updated_at')->nullable()->after('draft');
            $table->index(['user_id', 'archived_at']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->timestamp('edited_at')->nullable()->after('type');
            $table->string('attachment_path', 2048)->nullable()->after('edited_at');
            $table->string('attachment_name', 255)->nullable()->after('attachment_path');
            $table->string('attachment_mime', 128)->nullable()->after('attachment_name');
            $table->unsignedBigInteger('attachment_size')->nullable()->after('attachment_mime');
            $table->unsignedInteger('attachment_duration')->nullable()->after('attachment_size');
            $table->unsignedInteger('attachment_width')->nullable()->after('attachment_duration');
            $table->unsignedInteger('attachment_height')->nullable()->after('attachment_width');
            $table->index(['conversation_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['conversation_id', 'type']);
            $table->dropColumn([
                'edited_at',
                'attachment_path',
                'attachment_name',
                'attachment_mime',
                'attachment_size',
                'attachment_duration',
                'attachment_width',
                'attachment_height',
            ]);
        });

        Schema::table('conversation_user', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'archived_at']);
            $table->dropColumn([
                'role',
                'muted_until',
                'archived_at',
                'pinned_at',
                'draft',
                'draft_updated_at',
            ]);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['title', 'description', 'avatar_url']);
        });
    }
};
