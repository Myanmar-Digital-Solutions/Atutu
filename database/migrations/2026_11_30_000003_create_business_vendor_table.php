<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_vendor')) {
            Schema::create('business_vendor', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('business_id')->constrained()->cascadeOnDelete();
                $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['business_id', 'vendor_id']);
            });
        }

        DB::table('vendors')
            ->whereNotNull('business_id')
            ->select(['id', 'business_id'])
            ->orderBy('id')
            ->chunkById(200, function ($vendors): void {
                $now = now();

                DB::table('business_vendor')->insertOrIgnore(
                    $vendors->map(fn ($vendor): array => [
                        'business_id' => $vendor->business_id,
                        'vendor_id' => $vendor->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all()
                );
            });

        if (! Schema::hasColumn('vendors', 'business_id')) {
            return;
        }

        // SQLite stores foreign keys inside the table definition and refuses to drop
        // a column that a constraint references, so the legacy column is left in place
        // there. The pivot table is the source of truth either way.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropForeign(['business_id']);
        });

        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropColumn('business_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('vendors', 'business_id')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->foreignId('business_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('businesses')
                    ->nullOnDelete();
                $table->index('business_id');
            });
        }

        DB::table('business_vendor')
            ->orderBy('id')
            ->get()
            ->groupBy('vendor_id')
            ->each(function ($links): void {
                DB::table('vendors')
                    ->where('id', $links->first()->vendor_id)
                    ->update(['business_id' => $links->first()->business_id]);
            });

        Schema::dropIfExists('business_vendor');
    }
};
