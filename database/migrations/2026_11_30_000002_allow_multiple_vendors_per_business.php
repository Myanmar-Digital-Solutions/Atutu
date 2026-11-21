<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            $table->index('business_id');
        });

        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropUnique(['business_id']);
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            $table->unique('business_id');
        });

        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropIndex(['business_id']);
        });
    }
};
