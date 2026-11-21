<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Country/city directory for the multi-market platform. Additive: existing
 * modules and Myanmar-only behaviour are untouched until a country row is
 * resolved for a request.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('countries')) {
            Schema::create('countries', function (Blueprint $table): void {
                $table->id();
                $table->char('code', 2)->unique();
                $table->string('name', 80);
                $table->string('native_name', 80)->nullable();
                // Dial code without a leading "+", e.g. 95, 66, 65, 60.
                $table->string('dial_code', 4);
                $table->char('currency_code', 3);
                $table->string('timezone', 64);
                $table->string('default_locale', 12);
                $table->json('locales')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();

                $table->index(['is_active', 'position']);
            });
        }

        if (! Schema::hasTable('cities')) {
            Schema::create('cities', function (Blueprint $table): void {
                $table->id();
                $table->char('country_code', 2);
                $table->string('slug', 80);
                $table->string('name', 120);
                $table->string('native_name', 120)->nullable();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->string('timezone', 64)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();

                $table->unique(['country_code', 'slug']);
                $table->index(['country_code', 'is_active']);
                $table->foreign('country_code')
                    ->references('code')
                    ->on('countries')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cities');
        Schema::dropIfExists('countries');
    }
};
