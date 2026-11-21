<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mindfulness used to be a catalogue only the Atutu team could write to. These
 * columns let any signed-in user offer a book, talk, practice or guide, and keep
 * the offer out of the reading surfaces until an editor reviews it.
 *
 * `is_published` stays the single visibility switch every existing query already
 * honours, so an unreviewed contribution needs no new guard in the read paths —
 * `status` only records why an item is waiting, approved or declined.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('mindfulness_items', 'status')) {
            return;
        }

        Schema::table('mindfulness_items', function (Blueprint $table): void {
            $table->string('origin', 12)->default('admin')->after('type');
            $table->string('status', 16)->default('approved')->after('is_published');
            $table->string('source_url', 600)->nullable()->after('description');
            $table->foreignId('reviewed_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_note', 255)->nullable()->after('reviewed_at');

            $table->index(['status', 'created_by'], 'mindfulness_items_review_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('mindfulness_items', 'status')) {
            return;
        }

        Schema::table('mindfulness_items', function (Blueprint $table): void {
            $table->dropIndex('mindfulness_items_review_index');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['origin', 'status', 'source_url', 'reviewed_at', 'review_note']);
        });
    }
};
