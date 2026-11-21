<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dictionary_entries', function (Blueprint $table) {
            $table->longText('myanmar_search')->nullable()->after('myanmar');
            $table->longText('definition_html')->nullable()->after('definition');
            $table->json('keywords')->nullable()->after('synonyms');
            $table->string('source', 24)->default('atutu')->after('category');
            $table->string('source_ref', 64)->nullable()->after('source');
            $table->string('image_path', 255)->nullable()->after('source_ref');
            $table->string('image_mime', 32)->nullable()->after('image_path');
            $table->unsignedInteger('frequency')->default(0)->after('is_featured');
            $table->boolean('is_curated')->default(false)->after('frequency');

            $table->index('source');
            $table->unique(['source', 'source_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('dictionary_entries', function (Blueprint $table) {
            $table->dropUnique(['source', 'source_ref']);
            $table->dropIndex(['source']);
            $table->dropColumn([
                'myanmar_search',
                'definition_html',
                'keywords',
                'source',
                'source_ref',
                'image_path',
                'image_mime',
                'frequency',
                'is_curated',
            ]);
        });
    }
};
