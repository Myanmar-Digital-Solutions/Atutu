<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The ground an agent actually stands on, and the one door out of "you may not".
 *
 * `territory_boundaries` turns a rung of `geo_divisions` from a name plus a centroid
 * into a shape. A centroid can say which township a merchant is nearest to, which is
 * a guess; a ring can say whether a point is inside the township at all, and that is
 * what makes "data ပိုင်ဆိုင်မှု belongs to this representative" enforceable rather than
 * decorative. Neither MySQL nor SQLite is asked to do geometry here: the ring is read
 * from JSON in PHP, and only its bounding box lives in columns, so the same prefilter
 * SQL runs on both engines and on the dev snapshot alike.
 *
 * `source` is provenance, not a label. An `osm` ring is the OpenStreetMap outline and
 * gets replaced when the snapshot refreshes; a `drawn` ring is an operator's
 * correction, and the importer must never overwrite it, because a township whose
 * boundary was traced by hand is exactly the one that OSM got wrong.
 *
 * `territory_change_requests` is the branch the platform owes anyone it refuses. An
 * agent may not delete a listing or rewrite a township, and a bare "မရဘူး" teaches
 * them nothing — so every blocked action carries the reason code that blocked it, the
 * state of the row when they asked, and what they wanted instead, and an admin decides.
 *
 * `pending_key` repeats the trick this module already uses for `exclusive_key`: only
 * one live request per person, per row, per action. It is NULL once a decision lands,
 * so the same merchant can be asked about again next month, and both engines ignore
 * the NULLs in the unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('territory_boundaries')) {
            Schema::create('territory_boundaries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('territory_id')->unique()->constrained('geo_divisions')->cascadeOnDelete();
                // osm = outline from the OpenStreetMap snapshot, refreshable.
                // drawn = traced or corrected by an operator, never overwritten.
                $table->string('source', 8)->default('osm');
                $table->unsignedBigInteger('osm_relation_id')->nullable();
                // Closed ring as [[lng, lat], ...] in GeoJSON order, so a map layer
                // can draw it without a conversion step.
                $table->json('ring');
                $table->char('ring_hash', 32);
                $table->unsignedSmallInteger('vertex_count')->default(0);
                $table->decimal('min_lat', 10, 7)->nullable();
                $table->decimal('max_lat', 10, 7)->nullable();
                $table->decimal('min_lng', 10, 7)->nullable();
                $table->decimal('max_lng', 10, 7)->nullable();
                $table->decimal('area_km2', 12, 3)->nullable();
                $table->foreignId('revised_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('revised_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['min_lat', 'max_lat']);
                $table->index(['min_lng', 'max_lng']);
                $table->index(['source', 'is_active']);
            });
        }

        if (! Schema::hasTable('territory_change_requests')) {
            Schema::create('territory_change_requests', function (Blueprint $table): void {
                $table->id();
                // The person who asked, and the seat they were acting through. The
                // seat may be released later, but the request and its decision stay.
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('agent_id')->nullable()->constrained('territory_agents')->nullOnDelete();
                $table->foreignId('territory_id')->nullable()->constrained('geo_divisions')->nullOnDelete();
                // business | area | geo_division | territory_business_link
                $table->string('entity_type', 32);
                // NULL for a create request, which has no row yet.
                $table->unsignedBigInteger('entity_id')->nullable();
                // The name as it read when the request was filed, so a queue stays
                // legible after the row itself is renamed or retired.
                $table->string('entity_name', 160)->nullable();
                // edit | delete | create | move
                $table->string('action', 8);
                // Which guard stopped the agent, from the platform's own reason codes.
                $table->string('reason_code', 40);
                // pending | approved | rejected | needs_info | withdrawn
                $table->string('status', 12)->default('pending');
                $table->string('request_note', 500)->nullable();
                // The agent's account of the circumstances, kept beside the machine
                // snapshot of the row so a decision does not rely on memory.
                $table->text('condition_note')->nullable();
                $table->json('condition_snapshot')->nullable();
                $table->json('proposed_payload')->nullable();
                $table->string('pending_key', 80)->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->string('decision_note', 280)->nullable();
                // When an approved change actually landed, which is not always the
                // moment it was approved.
                $table->timestamp('applied_at')->nullable();
                $table->timestamps();

                $table->unique('pending_key');
                $table->index(['entity_type', 'entity_id']);
                $table->index(['status', 'requested_at']);
                $table->index(['agent_id', 'status']);
                $table->index(['user_id', 'status']);
                $table->index(['territory_id', 'status']);
                $table->index(['reason_code', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('territory_change_requests');
        Schema::dropIfExists('territory_boundaries');
    }
};
