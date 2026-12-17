<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The trading documents: estimates, invoices, bills and credit notes, plus the
 * money that settles them.
 *
 * Line items may point at the platform item master (`market_price_items`) so a
 * product entered once is priced and described the same way everywhere; a free
 * text line is equally valid. Amounts are whole ATT and are stored denormalised
 * on the document so reports never sum the rows again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_documents')) {
            Schema::connection('business')->create('accounting_documents', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('kind', 20);
                $table->string('direction', 4)->default('in');
                $table->string('number', 40);
                $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
                $table->string('status', 30)->default('draft');
                $table->date('issue_date');
                $table->date('due_date')->nullable();
                $table->string('reference', 80)->nullable();
                $table->string('currency', 3)->default('MMK');
                $table->bigInteger('subtotal')->default(0);
                $table->bigInteger('discount')->default(0);
                $table->bigInteger('tax_total')->default(0);
                $table->bigInteger('grand_total')->default(0);
                $table->bigInteger('amount_paid')->default(0);
                $table->bigInteger('balance')->default(0);
                $table->text('notes')->nullable();
                $table->foreignId('journal_id')->nullable()->constrained('accounting_journals')->nullOnDelete();
                $table->foreignId('reverses_document_id')->nullable()->constrained('accounting_documents')->nullOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('mailed_at')->nullable();
                $table->timestamp('voided_at')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'kind', 'number']);
                $table->index(['workspace_id', 'kind', 'status']);
                $table->index(['workspace_id', 'due_date']);
                $table->index(['party_id', 'status']);
                $table->index('created_by');
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_document_items')) {
            Schema::connection('business')->create('accounting_document_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('document_id')->constrained('accounting_documents')->cascadeOnDelete();
                $table->unsignedBigInteger('item_id')->nullable();
                $table->unsignedSmallInteger('line_no')->default(1);
                $table->string('description', 255);
                $table->string('unit', 40)->nullable();
                $table->decimal('quantity', 12, 3)->default(1);
                $table->bigInteger('unit_price')->default(0);
                $table->foreignId('tax_rate_id')->nullable()->constrained('accounting_tax_rates')->nullOnDelete();
                $table->foreignId('expense_account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->bigInteger('tax_amount')->default(0);
                $table->bigInteger('line_total')->default(0);
                $table->timestamps();

                $table->index(['document_id', 'line_no']);
                $table->index('item_id');
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_payments')) {
            Schema::connection('business')->create('accounting_payments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('kind', 20);
                $table->string('status', 20)->default('recorded');
                $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
                $table->string('number', 40);
                $table->bigInteger('amount')->default(0);
                $table->date('paid_on');
                $table->string('method', 20)->default('bank');
                $table->string('reference', 80)->nullable();
                $table->string('notes', 500)->nullable();
                $table->foreignId('account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->foreignId('journal_id')->nullable()->constrained('accounting_journals')->nullOnDelete();
                $table->foreignId('bank_transaction_id')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'kind', 'number']);
                $table->index(['workspace_id', 'paid_on']);
                $table->index(['party_id', 'kind']);
                $table->index('bank_transaction_id');
                $table->index('created_by');
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_payment_allocations')) {
            Schema::connection('business')->create('accounting_payment_allocations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('payment_id')->constrained('accounting_payments')->cascadeOnDelete();
                $table->foreignId('document_id')->constrained('accounting_documents')->cascadeOnDelete();
                $table->bigInteger('amount')->default(0);
                $table->timestamps();

                $table->unique(['payment_id', 'document_id']);
                $table->index('document_id');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_payment_allocations');
        Schema::connection('business')->dropIfExists('accounting_payments');
        Schema::connection('business')->dropIfExists('accounting_document_items');
        Schema::connection('business')->dropIfExists('accounting_documents');
    }
};
