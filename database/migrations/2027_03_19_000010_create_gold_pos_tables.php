<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The gold counter: what a shop buys, sells, melts, exchanges and lends against,
 * branch by branch.
 *
 * Gold is weighed, not counted. So a weight is a whole number of micrograms and
 * a fineness is a whole number of grams per thousand — the two columns every
 * figure on this screen is derived from, and neither of them a float. The ladder
 * of Myanmar weights the shop types in only comes out even in micrograms, and
 * money is a whole kyat the same way, which is what lets a ticket post into Books
 * without a rounding step hiding somewhere under the arithmetic.
 *
 * A lot is one physical piece of gold standing in one branch. Stock never moves
 * by editing a lot: it moves by a row in `gold_pos_movements`, so the question
 * "where did that weight go?" has an answer a shop can hand to an auditor.
 *
 * Gold held as pawn is custody, not stock — the shop did not buy it and cannot
 * sell it until the borrower does not come back. It lives on the pawn row, and
 * only crosses into stock on forfeiture.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('gold_pos_branches')) {
            return;
        }

        Schema::connection('business')->create('gold_pos_branches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('name', 120);
            $table->string('code', 20);
            $table->boolean('is_head_office')->default(false);
            $table->string('address', 200)->nullable();
            $table->string('phone', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['workspace_id', 'code']);
            $table->index(['workspace_id', 'is_active']);
        });

        Schema::connection('business')->create('gold_pos_rates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('branch_id')->nullable()->constrained('gold_pos_branches')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->unsignedInteger('fineness');
            $table->bigInteger('price_per_kyattha')->default(0);
            $table->bigInteger('making_charge_per_kyattha')->default(0);
            $table->unsignedSmallInteger('wastage_bps')->default(0);
            $table->date('effective_on');
            $table->string('note', 200)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'kind', 'effective_on'], 'gold_pos_rates_card_index');
            $table->index(['workspace_id', 'branch_id'], 'gold_pos_rates_branch_index');
            $table->index('created_by');
        });

        Schema::connection('business')->create('gold_pos_lots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('branch_id')->constrained('gold_pos_branches')->restrictOnDelete();
            $table->string('number', 20);
            $table->string('label', 160);
            $table->string('kind', 20)->default('ornament');
            $table->unsignedBigInteger('item_id')->nullable();
            $table->unsignedInteger('fineness');
            $table->bigInteger('weight_ug')->default(0);
            $table->unsignedInteger('quantity')->default(1);
            $table->bigInteger('cost')->default(0);
            $table->bigInteger('making_charge')->default(0);
            $table->string('status', 20)->default('in_stock');
            $table->string('source', 20)->default('buy');
            $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
            $table->foreignId('melted_from_lot_id')->nullable()->constrained('gold_pos_lots')->nullOnDelete();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'status'], 'gold_pos_lots_status_index');
            $table->index(['branch_id', 'kind'], 'gold_pos_lots_branch_kind_index');
            $table->index(['workspace_id', 'fineness'], 'gold_pos_lots_fineness_index');
            $table->index('item_id');
        });

        Schema::connection('business')->create('gold_pos_pawns', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('branch_id')->constrained('gold_pos_branches')->restrictOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained('gold_pos_lots')->nullOnDelete();
            $table->string('number', 20);
            $table->foreignId('party_id')->constrained('accounting_parties')->restrictOnDelete();
            $table->string('description', 200);
            $table->unsignedInteger('fineness');
            $table->bigInteger('weight_ug')->default(0);
            $table->bigInteger('fine_weight_ug')->default(0);
            $table->bigInteger('valuation')->default(0);
            $table->bigInteger('principal')->default(0);
            $table->unsignedInteger('interest_bps')->default(0);
            $table->date('start_on');
            $table->date('due_on');
            $table->string('status', 20)->default('active');
            $table->bigInteger('principal_repaid')->default(0);
            $table->bigInteger('interest_repaid')->default(0);
            $table->unsignedSmallInteger('extensions')->default(0);
            $table->date('last_interest_on')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('journal_id')->nullable()->constrained('accounting_journals')->nullOnDelete();
            $table->string('currency', 3)->default('MMK');
            $table->string('payment_method', 20)->default('cash');
            $table->string('payment_reference', 60)->nullable();
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'status'], 'gold_pos_pawns_status_index');
            $table->index(['branch_id', 'due_on'], 'gold_pos_pawns_due_index');
            $table->index('party_id');
            $table->index('created_by');
        });

        Schema::connection('business')->create('gold_pos_tickets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('branch_id')->constrained('gold_pos_branches')->restrictOnDelete();
            $table->foreignId('target_branch_id')->nullable()->constrained('gold_pos_branches')->nullOnDelete();
            $table->string('number', 20);
            $table->string('kind', 20);
            $table->string('status', 20)->default('posted');
            $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
            $table->date('occurred_on');
            $table->string('currency', 3)->default('MMK');
            $table->bigInteger('gross_weight_ug')->default(0);
            $table->bigInteger('fine_weight_ug')->default(0);
            $table->bigInteger('wastage_ug')->default(0);
            $table->bigInteger('stock_in_value')->default(0);
            $table->bigInteger('stock_out_cost')->default(0);
            $table->bigInteger('sell_value')->default(0);
            $table->bigInteger('making_charge')->default(0);
            $table->bigInteger('discount')->default(0);
            $table->bigInteger('money_in')->default(0);
            $table->bigInteger('money_out')->default(0);
            $table->string('payment_method', 20)->default('cash');
            $table->string('payment_reference', 60)->nullable();
            $table->string('jeweler', 120)->nullable();
            $table->foreignId('journal_id')->nullable()->constrained('accounting_journals')->nullOnDelete();
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->string('void_reason', 300)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'kind', 'occurred_on'], 'gold_pos_tickets_kind_index');
            $table->index(['branch_id', 'status'], 'gold_pos_tickets_branch_index');
            $table->index('party_id');
            $table->index('created_by');
        });

        Schema::connection('business')->create('gold_pos_ticket_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('ticket_id')->constrained('gold_pos_tickets')->cascadeOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained('gold_pos_lots')->nullOnDelete();
            $table->string('direction', 10);
            $table->string('label', 160);
            $table->string('kind', 20)->default('ornament');
            $table->unsignedInteger('fineness');
            $table->bigInteger('weight_ug')->default(0);
            $table->unsignedInteger('quantity')->default(1);
            $table->bigInteger('rate_per_kyattha')->default(0);
            $table->bigInteger('making_charge')->default(0);
            $table->bigInteger('amount')->default(0);
            $table->bigInteger('cost')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['ticket_id', 'direction'], 'gold_pos_lines_ticket_index');
            $table->index(['workspace_id', 'lot_id'], 'gold_pos_lines_lot_index');
        });

        Schema::connection('business')->create('gold_pos_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('branch_id')->constrained('gold_pos_branches')->cascadeOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained('gold_pos_lots')->nullOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained('gold_pos_tickets')->nullOnDelete();
            $table->foreignId('pawn_id')->nullable()->constrained('gold_pos_pawns')->nullOnDelete();
            $table->string('kind', 20);
            $table->bigInteger('weight_ug')->default(0);
            $table->unsignedInteger('fineness')->nullable();
            $table->bigInteger('fine_weight_ug')->default(0);
            $table->bigInteger('value')->default(0);
            $table->date('occurred_on');
            $table->string('reason', 200)->nullable();
            $table->unsignedBigInteger('actor_member_id')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'occurred_on'], 'gold_pos_movements_when_index');
            $table->index(['branch_id', 'kind'], 'gold_pos_movements_branch_index');
            $table->index(['lot_id', 'kind'], 'gold_pos_movements_lot_index');
            $table->index('actor_member_id');
        });

        Schema::connection('business')->create('gold_pos_pawn_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('pawn_id')->constrained('gold_pos_pawns')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->bigInteger('amount')->default(0);
            $table->bigInteger('interest_outstanding')->default(0);
            $table->date('occurred_on');
            $table->string('payment_method', 20)->default('cash');
            $table->string('note', 300)->nullable();
            $table->foreignId('journal_id')->nullable()->constrained('accounting_journals')->nullOnDelete();
            $table->unsignedBigInteger('actor_member_id')->nullable();
            $table->timestamps();

            $table->index(['pawn_id', 'kind'], 'gold_pos_pawn_payments_pawn_index');
            $table->index(['workspace_id', 'occurred_on'], 'gold_pos_pawn_payments_when_index');
            $table->index('actor_member_id');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('gold_pos_pawn_payments');
        Schema::connection('business')->dropIfExists('gold_pos_movements');
        Schema::connection('business')->dropIfExists('gold_pos_ticket_lines');
        Schema::connection('business')->dropIfExists('gold_pos_tickets');
        Schema::connection('business')->dropIfExists('gold_pos_pawns');
        Schema::connection('business')->dropIfExists('gold_pos_lots');
        Schema::connection('business')->dropIfExists('gold_pos_rates');
        Schema::connection('business')->dropIfExists('gold_pos_branches');
    }
};
