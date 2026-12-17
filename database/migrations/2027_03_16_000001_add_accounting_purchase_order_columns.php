<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A purchase order is a document that commits money without moving it.
 *
 * It rides the same document table as an invoice because the line maths, the tax
 * rates and the item master are the same thing; what differs is that raising one
 * posts no journal, and that it ends by becoming a bill rather than by being
 * paid. `converted_*` keeps that handover provable in both directions, so a bill
 * can always name the order it arrived from.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'converted_from_document_id' => 'accounting_documents_converted_from_document_id_foreign',
        'converted_document_id' => 'accounting_documents_converted_document_id_foreign',
    ];

    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_documents')) {
            return;
        }

        Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
            if (! Schema::connection('business')->hasColumn('accounting_documents', 'expected_on')) {
                $table->date('expected_on')->nullable()->after('due_date');
            }

            if (! Schema::connection('business')->hasColumn('accounting_documents', 'converted_from_document_id')) {
                $table->foreignId('converted_from_document_id')
                    ->nullable()
                    ->after('reverses_document_id')
                    ->constrained('accounting_documents')
                    ->nullOnDelete();
            }

            if (! Schema::connection('business')->hasColumn('accounting_documents', 'converted_document_id')) {
                $table->foreignId('converted_document_id')
                    ->nullable()
                    ->after('converted_from_document_id')
                    ->constrained('accounting_documents')
                    ->nullOnDelete();
            }

            if (! Schema::connection('business')->hasColumn('accounting_documents', 'converted_at')) {
                $table->timestamp('converted_at')->nullable()->after('converted_document_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_documents')) {
            return;
        }

        // MySQL refuses to drop a column a foreign key still needs, so the
        // constraints go first and only then the columns.
        foreach (self::COLUMNS as $column => $name) {
            if (Schema::connection('business')->hasColumn('accounting_documents', $column) && $this->hasForeignKey($name)) {
                Schema::connection('business')->table('accounting_documents', function (Blueprint $table) use ($name): void {
                    $table->dropForeign($name);
                });
            }
        }

        Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
            foreach ([...array_keys(self::COLUMNS), 'converted_at', 'expected_on'] as $column) {
                if (Schema::connection('business')->hasColumn('accounting_documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function hasForeignKey(string $name): bool
    {
        foreach (Schema::getForeignKeys('accounting_documents') as $key) {
            if (($key['name'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }
};
