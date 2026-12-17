<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank and wallet feeds, and the reconciliation that ties them to the books.
 *
 * A feed row is never a journal: it is evidence. Matching attaches it to the
 * payment or document it belongs to, and only then does the ledger see it.
 * `external_id` makes an import idempotent, which is what lets the wallet feed
 * be replayed after a failure without double-counting a day of sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_bank_accounts')) {
            Schema::connection('business')->create('accounting_bank_accounts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('name', 120);
                $table->string('bank_name', 120)->nullable();
                $table->string('account_number', 60)->nullable();
                $table->string('kind', 20)->default('bank');
                $table->foreignId('account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->unsignedBigInteger('wallet_user_id')->nullable();
                $table->bigInteger('opening_balance')->default(0);
                $table->date('opening_balance_on')->nullable();
                $table->string('currency', 3)->default('MMK');
                $table->boolean('is_default')->default(false);
                $table->string('status', 20)->default('active');
                $table->timestamps();

                $table->unique(['workspace_id', 'name']);
                $table->index(['workspace_id', 'kind']);
                $table->index('wallet_user_id');
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_bank_transactions')) {
            Schema::connection('business')->create('accounting_bank_transactions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('bank_account_id')->constrained('accounting_bank_accounts')->cascadeOnDelete();
                $table->date('occurred_on');
                $table->string('description', 255)->nullable();
                $table->string('reference', 80)->nullable();
                $table->bigInteger('amount')->default(0);
                $table->string('source', 20)->default('statement');
                $table->string('external_id', 80)->nullable();
                $table->string('status', 20)->default('uncleared');
                $table->foreignId('matched_document_id')->nullable()->constrained('accounting_documents')->nullOnDelete();
                $table->foreignId('matched_party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
                $table->timestamps();

                // The auto name for three columns passes MySQL's 64-character
                // identifier limit, so the index is named here instead.
                $table->index(['workspace_id', 'status', 'occurred_on'], 'accounting_bank_txn_workspace_status_date_index');
                $table->index(['bank_account_id', 'occurred_on']);
                $table->unique(['bank_account_id', 'external_id']);
            });

            Schema::connection('business')->table('accounting_payments', function (Blueprint $table): void {
                $table->foreign('bank_transaction_id')->references('id')->on('accounting_bank_transactions')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_bank_transactions');
        Schema::connection('business')->dropIfExists('accounting_bank_accounts');
    }
};
