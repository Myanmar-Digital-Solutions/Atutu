<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A shop knows two things about a thing it sells: what it is worth and how many
 * are on the shelf. The catalogue answers the first; until now nothing here
 * answered the second, so "do I have enough to sell this?" was a question the
 * merchant asked a person standing in the storeroom.
 *
 * Zoho Books answers it from the documents themselves: goods arrive on a
 * purchase order receipt or a bill, leave on an invoice, come back on a credit
 * note, and the running total is the stock on hand. That is what these rows
 * record — one signed quantity per movement, never an overwrite of a current
 * number. A total can always be re-derived from the movements that made it,
 * which is the same promise the ledger makes about money.
 *
 * The second rule matters as much as the first: a stock movement is a quantity,
 * not a posting. Nothing here touches a journal, so the books stay balanced by
 * the accounts already written, and the shelf count is read beside them rather
 * than woven into them. Valuing stock is therefore a report, not a restatement
 * of what was earned.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('accounting_items')
            && ! Schema::connection('business')->hasColumn('accounting_items', 'track_stock')) {
            Schema::connection('business')->table('accounting_items', function (Blueprint $table): void {
                // Counting is opt-in: a wedding shoot has no quantity on hand,
                // and a line of service must not be refused for want of one.
                $table->boolean('track_stock')->default(false)->after('kind');
                // The shelf level that is a signal to buy again, not a rule the
                // sale has to obey — overselling is reported, never blocked.
                $table->decimal('reorder_point', 12, 3)->default(0)->after('purchase_price');
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_stock_moves')) {
            Schema::connection('business')->create('accounting_stock_moves', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('accounting_item_id')->constrained('accounting_items')->cascadeOnDelete();
                // Which document moved it, when a document did. Kept so a shelf
                // figure can be traced back to the paper that caused it.
                $table->foreignId('document_id')->nullable()->constrained('accounting_documents')->nullOnDelete();
                // Signed: goods in are positive, goods out negative. The on-hand
                // figure is then a sum, and a voided document is undone by its
                // own opposite rather than by editing a number nobody can audit.
                $table->decimal('quantity', 12, 3);
                // opening | receipt | purchase | sale | return | adjust
                $table->string('source', 12);
                $table->date('occurred_on');
                $table->string('reason', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'accounting_item_id', 'occurred_on'], 'accounting_stock_moves_item_index');
                $table->index(['workspace_id', 'occurred_on'], 'accounting_stock_moves_window_index');
                $table->index('document_id');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_stock_moves');

        if (Schema::connection('business')->hasTable('accounting_items')
            && Schema::connection('business')->hasColumn('accounting_items', 'track_stock')) {
            Schema::connection('business')->table('accounting_items', function (Blueprint $table): void {
                $table->dropColumn(['track_stock', 'reorder_point']);
            });
        }
    }
};
