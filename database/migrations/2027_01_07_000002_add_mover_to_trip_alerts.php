<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_alerts', function (Blueprint $table) {
            $table->string('mover', 16)->default('self')->after('kind');
        });

        // A taxi alert watches the driver approach; every other pre-existing
        // alert watched the member's own position.
        DB::table('trip_alerts')->whereNotNull('ride_id')->update(['mover' => 'counterparty']);
    }

    public function down(): void
    {
        Schema::table('trip_alerts', function (Blueprint $table) {
            $table->dropColumn('mover');
        });
    }
};
