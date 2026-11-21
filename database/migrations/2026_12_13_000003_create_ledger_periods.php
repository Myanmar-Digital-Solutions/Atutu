<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive ledger period close log (Phase 3.6). A closed period freezes a trial
 * balance snapshot (credits must equal debits) for an inclusive time range. No
 * existing money table is altered and postings are never rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ledger_periods')) {
            return;
        }

        Schema::create('ledger_periods', function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            // DATETIME (not TIMESTAMP): two NOT NULL timestamp columns trip
            // MariaDB's implicit zero-date default under strict sql_mode.
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 20)->default('closed');
            $table->bigInteger('total_credits')->default(0);
            $table->bigInteger('total_debits')->default(0);
            $table->bigInteger('trial_balance')->default(0);
            $table->unsignedInteger('entry_count')->default(0);
            $table->unsignedInteger('wallet_count')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();

            $table->unique(['starts_at', 'ends_at'], 'ledger_periods_range_unique');
            $table->index('status', 'ledger_periods_status_index');
        });
    }

    public function down(): void
    {
        // Additive-only migration: rollback is by backup restore.
    }
};