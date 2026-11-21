<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The OSM snapshot keeps the Burmese name beside `name:en`, so a place listed
 * under its English name stays findable in Burmese. Additive: rows the importer
 * has not revisited keep `name_local` null.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('businesses') || Schema::hasColumn('businesses', 'name_local')) {
            return;
        }

        Schema::table('businesses', function (Blueprint $table): void {
            $table->string('name_local', 160)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('businesses', 'name_local')) {
            return;
        }

        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropColumn('name_local');
        });
    }
};
