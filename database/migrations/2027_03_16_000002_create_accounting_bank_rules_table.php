<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banking rules: what a statement row says decides what Books does with it.
 *
 * A rule is a set of conditions plus one action, evaluated in priority order
 * against uncleared rows only. The action never invents a second ledger path —
 * it goes through the same matching and document services a human would use, so
 * an auto-matched row is indistinguishable from a hand-matched one apart from
 * `rule_id`, which is what lets a merchant ask "why did the books decide that?".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_bank_rules')) {
            Schema::create('accounting_bank_rules', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('name', 120);
                // Empty means the rule runs against every bank account the workspace holds.
                $table->foreignId('bank_account_id')->nullable()->constrained('accounting_bank_accounts')->cascadeOnDelete();
                $table->boolean('match_all')->default(true);
                $table->json('conditions');
                $table->string('action', 24);
                $table->foreignId('account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
                $table->unsignedInteger('priority')->default(100);
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('applied_count')->default(0);
                $table->timestamp('last_applied_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['workspace_id', 'name']);
                $table->index(['workspace_id', 'is_active', 'priority']);
            });
        }

        if (
            Schema::hasTable('accounting_bank_transactions')
            && ! Schema::hasColumn('accounting_bank_transactions', 'rule_id')
        ) {
            Schema::table('accounting_bank_transactions', function (Blueprint $table): void {
                $table->foreignId('rule_id')
                    ->nullable()
                    ->after('matched_party_id')
                    ->constrained('accounting_bank_rules')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('accounting_bank_transactions')
            && Schema::hasColumn('accounting_bank_transactions', 'rule_id')
        ) {
            Schema::table('accounting_bank_transactions', function (Blueprint $table): void {
                $table->dropForeign(['rule_id']);
                $table->dropColumn('rule_id');
            });
        }

        Schema::dropIfExists('accounting_bank_rules');
    }
};
