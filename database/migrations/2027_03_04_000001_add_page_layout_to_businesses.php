<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            // Block order the AI layout automation proposed (and staff accepted).
            // Null means the public page keeps its built-in ordering.
            $table->json('page_layout')->nullable()->after('menu_images');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('page_layout');
        });
    }
};
