<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Books general ledger.
 *
 * Wallet stays the money authority (ADR-005): nothing here moves a balance. A
 * journal records the double-entry story of money that already moved, and money
 * that is only promised (an invoice, a bill) — which is exactly what a ledger is
 * for. Every journal must balance to the ATT, and only a system posting may skip
 * the balance check (none does).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_accounts')) {
            Schema::connection('business')->create('accounting_accounts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('code', 16);
                $table->string('name', 160);
                $table->string('type', 20);
                $table->string('subtype', 40)->nullable();
                $table->string('normal_balance', 6)->default('debit');
                $table->foreignId('parent_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->string('currency', 3)->default('MMK');
                $table->boolean('is_system')->default(false);
                $table->boolean('is_archived')->default(false);
                $table->text('description')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'code']);
                $table->index(['workspace_id', 'type']);
                $table->index(['workspace_id', 'subtype']);
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_journals')) {
            Schema::connection('business')->create('accounting_journals', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->date('posted_on');
                $table->string('reference', 60)->nullable();
                $table->string('memo', 255)->nullable();
                $table->string('status', 20)->default('posted');
                $table->string('source', 30)->default('manual');
                $table->string('source_key', 80)->nullable();
                $table->foreignId('reverses_journal_id')->nullable()->constrained('accounting_journals')->nullOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'posted_on']);
                $table->index(['workspace_id', 'status']);
                $table->unique(['workspace_id', 'source', 'source_key'], 'accounting_journals_ws_source_key_unique');
                $table->index('created_by');
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_journal_lines')) {
            Schema::connection('business')->create('accounting_journal_lines', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('journal_id')->constrained('accounting_journals')->cascadeOnDelete();
                $table->foreignId('account_id')->constrained('accounting_accounts')->restrictOnDelete();
                $table->bigInteger('debit')->default(0);
                $table->bigInteger('credit')->default(0);
                $table->string('memo', 255)->nullable();
                $table->nullableMorphs('party');
                $table->timestamps();

                $table->index(['account_id', 'created_at']);
                $table->index(['journal_id', 'account_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_journal_lines');
        Schema::connection('business')->dropIfExists('accounting_journals');
        Schema::connection('business')->dropIfExists('accounting_accounts');
    }
};
