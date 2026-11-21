<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive ledger hardening: explicit currency, reversal lineage and a
 * database-level guarantee that one entry group cannot post the same
 * direction twice to the same wallet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wallet_transactions')) {
            return;
        }

        if (! Schema::hasColumn('wallet_transactions', 'currency')) {
            Schema::table('wallet_transactions', function (Blueprint $table): void {
                $table->char('currency', 3)->default('ATT')->after('amount');
            });
        }

        if (! Schema::hasColumn('wallet_transactions', 'reverses_transaction_id')) {
            Schema::table('wallet_transactions', function (Blueprint $table): void {
                $table->unsignedBigInteger('reverses_transaction_id')->nullable()->after('type');
            });
        }

        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            $this->addReversalForeignKey();
        }

        $this->addUniqueEntryLegIndex();
    }

    public function down(): void
    {
        // Additive-only migration: rollback is by backup restore.
    }

    private function addReversalForeignKey(): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'wallet_transactions')
            ->where('CONSTRAINT_NAME', 'wallet_transactions_reverses_transaction_id_foreign')
            ->exists();

        if ($exists) {
            return;
        }

        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->foreign('reverses_transaction_id')
                ->references('id')
                ->on('wallet_transactions')
                ->nullOnDelete();
        });
    }

    private function addUniqueEntryLegIndex(): void
    {
        $indexes = collect(Schema::getIndexes('wallet_transactions'))
            ->pluck('columns')
            ->map(fn (array $columns): string => implode(',', $columns));

        if ($indexes->contains('entry_group,wallet_id,type')) {
            return;
        }

        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->unique(
                ['entry_group', 'wallet_id', 'type'],
                'wallet_transactions_entry_group_wallet_type_unique',
            );
        });
    }
};
