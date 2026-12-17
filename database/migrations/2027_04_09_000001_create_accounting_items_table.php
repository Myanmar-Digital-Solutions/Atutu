<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Books sells things, and until now a line of sale was free text typed onto one
 * document at a time. Zoho Books keeps an item catalogue instead: a thing is
 * described once — what it is called, how it is measured, which account its
 * money lands in, what it is taxed at, what it costs and what it sells for — and
 * every later line reads that entry rather than asking the merchant again.
 *
 * `accounting_items` is the Books half of that description. It deliberately does
 * not replace the platform item master: `item_id` points at a global item when the
 * thing is one Atutu already knows about, and the columns here hold only what the
 * ledger needs and the master cannot know — the accounts and the prices belong to
 * one workspace, not to the platform.
 *
 * `accounting_document_items.accounting_item_id` is what a line carries so the
 * posting can be re-derived server-side. The description and price are still
 * copied onto the line, because an invoice must read the same in ten years as the
 * day it was issued, whatever the catalogue has since been changed to.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_items')) {
            Schema::connection('business')->create('accounting_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->unsignedBigInteger('item_id')->nullable();
                $table->string('code', 32)->nullable();
                $table->string('name', 160);
                // sales | purchase | both — which side of the trade the item belongs to.
                $table->string('kind', 12)->default('sales');
                $table->string('unit', 40)->nullable();
                $table->foreignId('income_account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->foreignId('purchase_account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->foreignId('tax_rate_id')->nullable()->constrained('accounting_tax_rates')->nullOnDelete();
                $table->bigInteger('sales_price')->default(0);
                $table->bigInteger('purchase_price')->default(0);
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['workspace_id', 'code'], 'accounting_items_ws_code_unique');
                $table->index(['workspace_id', 'kind']);
                $table->index(['workspace_id', 'is_active']);
                $table->index('item_id');
            });
        }

        if (Schema::connection('business')->hasTable('accounting_document_items')
            && ! Schema::connection('business')->hasColumn('accounting_document_items', 'accounting_item_id')) {
            Schema::connection('business')->table('accounting_document_items', function (Blueprint $table): void {
                // Which catalogue entry the line came from, and — on the sales side —
                // which income account the line's revenue belongs to. The purchase
                // side already had `expense_account_id`; a line that sells needs the
                // mirror of it, because an item's whole purpose is to say where its
                // money lands without being asked again on every invoice.
                $table->unsignedBigInteger('accounting_item_id')->nullable()->after('item_id');
                $table->foreignId('income_account_id')->nullable()->after('expense_account_id')->constrained('accounting_accounts')->nullOnDelete();
                $table->index('accounting_item_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('business')->hasTable('accounting_document_items')
            && Schema::connection('business')->hasColumn('accounting_document_items', 'income_account_id')) {
            Schema::connection('business')->table('accounting_document_items', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('income_account_id');
            });
        }

        if (Schema::connection('business')->hasTable('accounting_document_items')
            && Schema::connection('business')->hasColumn('accounting_document_items', 'accounting_item_id')) {
            Schema::connection('business')->table('accounting_document_items', function (Blueprint $table): void {
                $table->dropIndex(['accounting_item_id']);
                $table->dropColumn('accounting_item_id');
            });
        }

        Schema::connection('business')->dropIfExists('accounting_items');
    }
};
