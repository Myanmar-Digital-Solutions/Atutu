<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The platform reads its catalogues from sources that publish them, and a fetched
 * row is a claim somebody else made, not a fact Atutu owns. So the harvester never
 * writes a catalogue table on its own: it files a proposal, and an admin turning
 * that proposal into a `businesses`, `bus_routes` or `shorts` row is the only way
 * the content reaches a member.
 *
 * `harvest_sources` is the registry an operator edits — one row per feed, with the
 * hosts it may be talked to, how often it runs and what happens when a previously
 * approved row changes. `harvest_items` is the queue itself: the normalized fields
 * an approval will write (`payload`), a slice of what the source actually said
 * (`raw`) so a reviewer can check the wording, and the provenance a member can be
 * pointed at later (`source_url`, `license`, `attribution`).
 *
 * The unique key on (source, external_id, fingerprint) is what makes a scheduler
 * safe to run every hour: the same content produces no new row, while changed
 * content produces a new one and supersedes the pending proposal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('harvest_sources', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 160);
            $table->string('target', 40);
            // overpass | wiktionary | commons | json | html | file
            $table->string('kind', 20)->default('json');
            $table->string('url', 500)->nullable();
            // Query language, selector or search term, depending on the kind.
            $table->text('query')->nullable();
            $table->json('hosts')->nullable();
            $table->json('params')->nullable();
            // What to do when a row the source already supplied changes: queue a
            // proposal, apply it without asking, or ignore it.
            $table->string('on_change', 20)->default('approve');
            $table->boolean('review_required')->default(true);
            $table->unsignedSmallInteger('max_items')->default(100);
            // hourly | daily | weekly — read by the scheduler.
            $table->string('schedule', 20)->default('daily');
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 20)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->json('last_counts')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['enabled', 'target']);
            $table->index(['target', 'schedule']);
            $table->index('last_run_at');
        });

        Schema::create('harvest_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('harvest_source_id')->constrained('harvest_sources')->cascadeOnDelete();
            $table->string('target', 40);
            // The id the source gives this thing, so a re-run recognises it.
            $table->string('external_id', 190);
            $table->string('fingerprint', 64);
            $table->string('action', 12)->default('create');
            // The catalogue row an `update` proposal would change.
            $table->unsignedBigInteger('existing_id')->nullable();
            $table->string('title', 200);
            $table->string('summary', 300)->nullable();
            $table->json('payload');
            $table->json('raw')->nullable();
            $table->string('source_url', 500)->nullable();
            $table->string('license', 80)->nullable();
            $table->string('attribution', 200)->nullable();
            $table->unsignedTinyInteger('confidence')->default(0);
            $table->string('status', 16)->default('pending');
            // Why it failed or was skipped — the operator reads this, not a log.
            $table->string('message', 500)->nullable();
            $table->string('auditable_type', 120)->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(
                ['harvest_source_id', 'external_id', 'fingerprint'],
                'harvest_items_dedupe_unique',
            );
            $table->index(['status', 'target', 'created_at'], 'harvest_items_queue_index');
            $table->index(['target', 'external_id'], 'harvest_items_lookup_index');
            $table->index(['harvest_source_id', 'status']);
            $table->index(['auditable_type', 'auditable_id'], 'harvest_items_subject_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('harvest_items');
        Schema::dropIfExists('harvest_sources');
    }
};
