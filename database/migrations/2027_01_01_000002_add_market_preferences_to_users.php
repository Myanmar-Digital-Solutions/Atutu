<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Country/city preferences on the profile. Null means "not chosen": the
 * resolver then falls back to the phone dial code and finally the platform
 * default, so existing users keep Myanmar behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->char('country_code', 2)->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->index('country_code');
            $table->index('city_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['country_code']);
            $table->dropIndex(['city_id']);
            $table->dropColumn(['country_code', 'city_id']);
        });
    }
};
