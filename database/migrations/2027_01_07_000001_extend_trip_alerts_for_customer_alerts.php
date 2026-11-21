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
            $table->string('context', 24)->default('travel')->after('transport');
            $table->string('audience', 16)->default('customer')->after('context');
            $table->string('kind', 20)->default('arrival')->after('audience');
            $table->string('source_type', 40)->nullable()->after('kind');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->foreignId('counterparty_user_id')->nullable()->after('source_id')
                ->constrained('users')->nullOnDelete();

            $table->index(['context', 'status']);
            $table->index(['source_type', 'source_id']);
            $table->index(['audience', 'status']);
            $table->index(['counterparty_user_id', 'status']);
        });

        DB::table('trip_alerts')->whereNotNull('ride_id')->update([
            'context' => 'travel',
            'source_type' => 'taxi_ride',
        ]);

        DB::table('trip_alerts')->whereNotNull('ride_id')->update([
            'source_id' => DB::raw('ride_id'),
        ]);
    }

    public function down(): void
    {
        Schema::table('trip_alerts', function (Blueprint $table) {
            $table->dropIndex(['context', 'status']);
            $table->dropIndex(['source_type', 'source_id']);
            $table->dropIndex(['audience', 'status']);
            $table->dropIndex(['counterparty_user_id', 'status']);
            $table->dropConstrainedForeignId('counterparty_user_id');
            $table->dropColumn(['context', 'audience', 'kind', 'source_type', 'source_id']);
        });
    }
};
