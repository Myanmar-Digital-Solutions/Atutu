<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_listings', function (Blueprint $table) {
            $table->string('sale_mode', 16)->default('public')->after('listing_type');

            $table->index(['sale_mode', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_listings', function (Blueprint $table) {
            $table->dropIndex(['sale_mode', 'status']);
            $table->dropColumn('sale_mode');
        });
    }
};
