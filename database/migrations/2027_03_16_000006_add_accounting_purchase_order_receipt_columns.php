<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What has actually arrived against a purchase order line.
 *
 * A order says what was asked for; receiving is a separate event, often partial,
 * so the received quantity sits beside the ordered one instead of replacing it.
 * The bill a merchant pays is written from what arrived, which is the only
 * difference between this and a plain purchase.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_document_items')) {
            return;
        }

        Schema::connection('business')->table('accounting_document_items', function (Blueprint $table): void {
            if (! Schema::connection('business')->hasColumn('accounting_document_items', 'received_quantity')) {
                $table->decimal('received_quantity', 14, 3)->default(0)->after('quantity');
            }

            if (! Schema::connection('business')->hasColumn('accounting_document_items', 'received_on')) {
                $table->date('received_on')->nullable()->after('received_quantity');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_document_items')) {
            return;
        }

        Schema::connection('business')->table('accounting_document_items', function (Blueprint $table): void {
            foreach (['received_on', 'received_quantity'] as $column) {
                if (Schema::connection('business')->hasColumn('accounting_document_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
