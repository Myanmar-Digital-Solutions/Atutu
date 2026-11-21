<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026_11_30_000003 dropped `vendors.business_id` inside up(). This migration
 * is additive-only: it restores the column when it is gone and backfills it
 * from the `business_vendor` pivot, which stays authoritative.
 *
 * The historical migration is deliberately left untouched — editing it would
 * break every environment that has already run it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vendors')) {
            return;
        }

        if (! Schema::hasColumn('vendors', 'business_id')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->foreignId('business_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('businesses')
                    ->nullOnDelete();
            });
        }

        $this->backfillFromPivot();
    }

    public function down(): void
    {
        // Intentionally empty: dropping the column would discard data again.
    }

    private function backfillFromPivot(): void
    {
        if (! Schema::hasTable('business_vendor')) {
            return;
        }

        DB::table('business_vendor')
            ->join('vendors', 'vendors.id', '=', 'business_vendor.vendor_id')
            ->whereNull('vendors.business_id')
            ->orderBy('business_vendor.id')
            ->select([
                'business_vendor.id as link_id',
                'business_vendor.vendor_id',
                'business_vendor.business_id',
            ])
            ->chunk(200, function ($links): void {
                foreach ($links as $link) {
                    DB::table('vendors')
                        ->where('id', $link->vendor_id)
                        ->whereNull('business_id')
                        ->update(['business_id' => $link->business_id]);
                }
            });
    }
};
