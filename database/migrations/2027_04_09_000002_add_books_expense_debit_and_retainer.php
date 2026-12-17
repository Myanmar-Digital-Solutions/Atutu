<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Three documents a real bookkeeper keeps that Books did not have.
 *
 * `expense` is money out with no bill behind it — the taxi, the stationer, the
 * repair paid on the spot. It never becomes a payable, because nothing is owed to
 * anybody the moment it is issued: the cash has already gone. That is why it needs
 * `paid_account_id`, the drawer or the current account the money left, which the
 * invoice and the bill never name because their money has not moved yet.
 *
 * `debit_note` is the purchase side of a credit note: goods go back to the vendor
 * and the payable shrinks. Books could only reduce what a customer owed.
 *
 * `retainer` is money taken before the work. It is billed like an invoice and
 * collected like an invoice, but until the work is done it is not income — it is
 * something the workspace holds for someone else, so it credits advances rather
 * than revenue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('accounting_documents')
            && ! Schema::connection('business')->hasColumn('accounting_documents', 'paid_account_id')) {
            Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
                $table->foreignId('paid_account_id')->nullable()->after('party_id')
                    ->constrained('accounting_accounts')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('business')->hasTable('accounting_documents')
            && Schema::connection('business')->hasColumn('accounting_documents', 'paid_account_id')) {
            Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('paid_account_id');
            });
        }
    }
};
