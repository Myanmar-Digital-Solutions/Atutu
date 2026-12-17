<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Myanmar's administrative geography as master data the platform owns.
 *
 * Nothing like this existed: `areas` (mini apps) holds 359 townships flattened out
 * of the OpenStreetMap snapshot, and every other module keeps a free-text `city` or
 * `region` string, so "the township this record belongs to" was never answerable as
 * a join. Territory agents need it as a join, so the tree is the deliverable here.
 *
 * One self-referential table rather than a table per level, because the levels are
 * not fixed: the OSM snapshot carries region and township only, districts exist in
 * law and must be added by an operator, and ward-level rows may follow later. A
 * nullable `parent_id` with a `level` tag holds all three without a migration each
 * time the country's structure is described more finely.
 *
 * `areas.geo_division_id` is a bridge, not a replacement. `businesses.area_id` and
 * the places importer point at `areas`, and rewriting them onto a new table would
 * move live listings for no member-visible gain; the bridge lets a township's
 * coverage be read through either door while `areas` stays what it always was.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('geo_divisions')) {
            Schema::create('geo_divisions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('parent_id')->nullable()->constrained('geo_divisions')->restrictOnDelete();
                // region | district | township — the rung this row sits on.
                $table->string('level', 20);
                // Only meaningful on a top row: တိုင်းဒေသကြီး (region) vs ပြည်နယ် (state)
                // vs နေပြည်တော် (union territory). The three are one rung, not three.
                $table->string('kind', 24)->nullable();
                $table->string('name', 160);
                $table->string('name_local', 160)->nullable();
                $table->string('slug', 180)->unique();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->unsignedSmallInteger('position')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['parent_id']);
                $table->index(['level', 'is_active']);
                $table->index(['level', 'name']);
            });
        }

        if (Schema::hasTable('areas') && ! Schema::hasColumn('areas', 'geo_division_id')) {
            Schema::table('areas', function (Blueprint $table): void {
                $table->unsignedBigInteger('geo_division_id')->nullable()->after('city');

                $table->index(['geo_division_id'], 'areas_geo_division_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('areas') && Schema::hasColumn('areas', 'geo_division_id')) {
            Schema::table('areas', function (Blueprint $table): void {
                $table->dropIndex('areas_geo_division_index');
                $table->dropColumn('geo_division_id');
            });
        }

        Schema::dropIfExists('geo_divisions');
    }
};
