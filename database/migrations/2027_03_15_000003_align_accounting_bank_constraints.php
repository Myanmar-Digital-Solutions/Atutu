<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brings a database that was built before the bank-feed constraints existed up to
 * the schema `create_accounting_bank_tables` declares today.
 *
 * Those constraints arrived after the create migration had already run here, so
 * editing it in place would have left this installation without the idempotency
 * guarantee the wallet feed replays on: two imports of the same statement day
 * would both land. Every step is guarded, because a fresh install gets them from
 * the create migration and must not trip over a duplicate name.
 */
return new class extends Migration
{
    private const BANK_TXN = 'accounting_bank_transactions';

    public function up(): void
    {
        if (! Schema::hasTable(self::BANK_TXN)) {
            return;
        }

        Schema::table(self::BANK_TXN, function (Blueprint $table): void {
            if (! Schema::hasIndex(self::BANK_TXN, 'accounting_bank_txn_workspace_status_date_index')) {
                $table->index(['workspace_id', 'status', 'occurred_on'], 'accounting_bank_txn_workspace_status_date_index');
            }

            if (! Schema::hasIndex(self::BANK_TXN, 'accounting_bank_transactions_bank_account_id_occurred_on_index')) {
                $table->index(['bank_account_id', 'occurred_on']);
            }

            if (! Schema::hasIndex(self::BANK_TXN, 'accounting_bank_transactions_bank_account_id_external_id_unique')) {
                $table->unique(['bank_account_id', 'external_id']);
            }
        });

        if (
            Schema::connection('business')->hasTable('accounting_payments')
            && Schema::connection('business')->hasColumn('accounting_payments', 'bank_transaction_id')
            && ! $this->hasBankTransactionForeignKey()
        ) {
            Schema::connection('business')->table('accounting_payments', function (Blueprint $table): void {
                $table->foreign('bank_transaction_id')->references('id')->on(self::BANK_TXN)->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::connection('business')->hasTable('accounting_payments')
            && $this->hasBankTransactionForeignKey()
        ) {
            Schema::connection('business')->table('accounting_payments', function (Blueprint $table): void {
                $table->dropForeign('accounting_payments_bank_transaction_id_foreign');
            });
        }

        if (! Schema::hasTable(self::BANK_TXN)) {
            return;
        }

        Schema::table(self::BANK_TXN, function (Blueprint $table): void {
            if (Schema::hasIndex(self::BANK_TXN, 'accounting_bank_transactions_bank_account_id_external_id_unique')) {
                $table->dropUnique('accounting_bank_transactions_bank_account_id_external_id_unique');
            }

            if (Schema::hasIndex(self::BANK_TXN, 'accounting_bank_transactions_bank_account_id_occurred_on_index')) {
                $table->dropIndex('accounting_bank_transactions_bank_account_id_occurred_on_index');
            }

            if (Schema::hasIndex(self::BANK_TXN, 'accounting_bank_txn_workspace_status_date_index')) {
                $table->dropIndex('accounting_bank_txn_workspace_status_date_index');
            }
        });
    }

    private function hasBankTransactionForeignKey(): bool
    {
        foreach (Schema::getForeignKeys('accounting_payments') as $key) {
            if (in_array('bank_transaction_id', (array) ($key['columns'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }
};
