<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('accounting_documents')
            && ! Schema::connection('business')->hasColumn('accounting_documents', 'price_list_id')) {
            Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
                $table->foreignId('price_list_id')->nullable()->after('template_id')
                    ->constrained('price_lists')->nullOnDelete();
                $table->index(['workspace_id', 'price_list_id'], 'accounting_documents_price_list_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('business')->hasTable('accounting_documents')
            && Schema::connection('business')->hasColumn('accounting_documents', 'price_list_id')) {
            Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('price_list_id');
                $table->dropIndex('accounting_documents_price_list_index');
            });
        }
    }
};
