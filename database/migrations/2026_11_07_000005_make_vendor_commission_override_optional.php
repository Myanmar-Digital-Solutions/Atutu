<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->unsignedTinyInteger('commission_rate')->nullable()->default(null)->change();
        });

        // Shops that still carry the old fixed 10% default should follow the
        // platform fee configured in Settings > Shop from now on.
        DB::table('vendors')->where('commission_rate', 10)->update(['commission_rate' => null]);
    }

    public function down(): void
    {
        DB::table('vendors')->whereNull('commission_rate')->update(['commission_rate' => 10]);

        Schema::table('vendors', function (Blueprint $table) {
            $table->unsignedTinyInteger('commission_rate')->nullable(false)->default(10)->change();
        });
    }
};
