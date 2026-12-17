<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Communication layer additions on top of the existing streams.
 *
 * `user_notifications` (the stream) and `conversations`/`messages` (Chat) exist and
 * stay authoritative. What was missing: per-user channel preferences, reusable
 * message templates a workspace may edit, and announcements with a publish window.
 * A preference row is an opt-out; absence of a row means "deliver as usual", so
 * adding a new notification type never needs a migration or a backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_preferences')) {
            Schema::create('notification_preferences', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('channel', 20)->default('in_app');
                $table->string('type_key', 80);
                $table->boolean('enabled')->default(true);
                $table->timestamps();

                $table->unique(['user_id', 'channel', 'type_key'], 'notification_preferences_pair_unique');
            });
        }

        if (! Schema::connection('business')->hasTable('message_templates')) {
            Schema::connection('business')->create('message_templates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id')->nullable();
                $table->string('kind', 20)->default('in_app');
                $table->string('key', 80);
                $table->string('name', 120);
                $table->string('subject', 200)->nullable();
                $table->text('body');
                $table->json('placeholders')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['workspace_id', 'kind', 'key'], 'message_templates_lookup_index');
            });
        }

        if (! Schema::connection('business')->hasTable('announcements')) {
            Schema::connection('business')->create('announcements', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id')->nullable();
                $table->string('scope', 10)->default('workspace');
                $table->string('audience', 20)->default('all');
                $table->string('app', 40)->nullable();
                $table->string('title', 160);
                $table->text('body');
                $table->timestamp('published_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['scope', 'published_at'], 'announcements_publish_index');
                $table->index(['workspace_id', 'audience'], 'announcements_audience_index');
                $table->index('created_by');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('announcements');
        Schema::connection('business')->dropIfExists('message_templates');
        Schema::dropIfExists('notification_preferences');
    }
};
