<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->string('subcategory', 60)->nullable()->after('category');
            $table->string('business_type', 40)->nullable()->after('subcategory');
            $table->json('tags')->nullable()->after('amenities');
            $table->json('services')->nullable()->after('tags');
            $table->json('payment_methods')->nullable()->after('services');
            $table->json('special_hours')->nullable()->after('opening_hours');
            $table->string('hours_note', 160)->nullable()->after('special_hours');
            $table->unsignedSmallInteger('established_year')->nullable()->after('price_level');
            $table->unsignedBigInteger('price_range_min')->nullable()->after('price_level');
            $table->unsignedBigInteger('price_range_max')->nullable()->after('price_level');
            $table->string('timezone', 64)->nullable()->after('price_level');

            $table->index(['category', 'subcategory'], 'businesses_taxonomy_idx');
            $table->index('business_type', 'businesses_type_idx');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropIndex('businesses_taxonomy_idx');
            $table->dropIndex('businesses_type_idx');
            $table->dropColumn([
                'subcategory',
                'business_type',
                'tags',
                'services',
                'payment_methods',
                'special_hours',
                'hours_note',
                'established_year',
                'price_range_min',
                'price_range_max',
                'timezone',
            ]);
        });
    }
};
