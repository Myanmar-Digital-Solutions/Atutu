<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A book of accounts says what happened. It cannot say what was meant to happen,
 * which is the other half of running a shop: this month the electricity bill was
 * supposed to be 12,000, and it was 19,400.
 *
 * Zoho Books keeps that plan beside the ledger as budgets, and the merchant reads
 * the two together. Nothing here changes a posting: a budget is a number someone
 * wrote down about an account for a stretch of time, and the ledger is asked for
 * its own figures only when the report is read. That is what lets a budget be
 * edited or deleted on a Tuesday without touching one journal.
 *
 * The monthly split is optional because a small shop plans a year, not twelve
 * months. When lines exist they are the plan; when they do not, the period amount
 * is spread evenly across the months it covers. `amount` always equals whichever
 * of those the workspace chose, so a report can read one column and agree with
 * the lines beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_budgets')) {
            Schema::connection('business')->create('accounting_budgets', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                // The account the plan is about — an expense line, but a merchant
                // may as easily cap what they intend to sell.
                $table->foreignId('account_id')->constrained('accounting_accounts')->cascadeOnDelete();
                $table->date('period_start');
                $table->date('period_end');
                $table->bigInteger('amount')->default(0);
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                // One plan per account per stretch of time: two budgets for the
                // same month would make the variance a matter of which one is read.
                $table->unique(['workspace_id', 'account_id', 'period_start', 'period_end'], 'accounting_budgets_ws_account_period_unique');
                $table->index(['workspace_id', 'period_start']);
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_budget_lines')) {
            Schema::connection('business')->create('accounting_budget_lines', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('budget_id')->constrained('accounting_budgets')->cascadeOnDelete();
                // Always the first day of the month it plans, so a report can group
                // by it without normalising dates row by row.
                $table->date('month');
                $table->bigInteger('amount')->default(0);
                $table->timestamps();

                $table->unique(['budget_id', 'month'], 'accounting_budget_lines_budget_month_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_budget_lines');
        Schema::connection('business')->dropIfExists('accounting_budgets');
    }
};
