<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive reconciliation log (Phase 3.5). Each row snapshots a provider's
 * reported settled top-ups against the credits actually posted to wallets, so
 * a missing or duplicated ledger leg surfaces as a variance. No existing money
 * table is altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ledger_reconciliations')) {
            return;
        }

        Schema::create('ledger_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 40);
            $table->char('currency', 3)->default('ATT');
            $table->bigInteger('provider_amount')->default(0);
            $table->bigInteger('ledger_amount')->default(0);
            $table->bigInteger('variance')->default(0);
            $table->string('status', 20)->default('matched');
            $table->unsignedInteger('payment_count')->default(0);
            $table->json('details')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();

            $table->index(['provider', 'reconciled_at'], 'ledger_recon_provider_at_index');
            $table->index('status', 'ledger_recon_status_index');
        });
    }

    public function down(): void
    {
        // Additive-only migration: rollback is by backup restore.
    }
};