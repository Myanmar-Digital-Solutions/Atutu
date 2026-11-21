<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive currency registry and FX table (Phase 3.7 / TD-13). Existing money
 * columns are untouched; ATT stays the default. The registry only describes
 * currencies and conversion rates for new work.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table): void {
                $table->id();
                $table->char('code', 3)->unique();
                $table->string('name');
                $table->string('symbol', 16)->nullable();
                // The platform stores whole units for ATT (exponent 0); currencies
                // with subunits (USD, THB, ...) declare their ISO minor units.
                $table->unsignedTinyInteger('minor_units')->default(0);
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('exchange_rates')) {
            Schema::create('exchange_rates', function (Blueprint $table): void {
                $table->id();
                $table->char('base_currency', 3);
                $table->char('quote_currency', 3);
                $table->decimal('rate', 20, 10);
                $table->timestamp('effective_at')->nullable();
                $table->string('source')->nullable();
                $table->timestamps();

                $table->index(
                    ['base_currency', 'quote_currency', 'effective_at'],
                    'exchange_rates_base_quote_effective_index',
                );
                $table->unique(
                    ['base_currency', 'quote_currency', 'effective_at'],
                    'exchange_rates_base_quote_effective_unique',
                );
            });
        }
    }

    public function down(): void
    {
        // Additive-only migration: rollback is by backup restore.
    }
};