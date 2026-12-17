<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring documents: the template is the invoice, and the rule is the calendar.
 *
 * A run copies the template's lines into a fresh document rather than editing a
 * stored one, so each period keeps its own numbers and its own journal. The
 * template row is only never deleted out from under a merchant's history, so
 * `document_id` goes null instead of cascading and the rule simply stops.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('accounting_recurring_rules')) {
            return;
        }

        Schema::connection('business')->create('accounting_recurring_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('document_id')->nullable()->constrained('accounting_documents')->nullOnDelete();
            $table->string('name', 120)->nullable();
            $table->string('frequency', 12)->default('monthly');
            $table->unsignedTinyInteger('interval')->default(1);
            $table->date('start_on');
            $table->date('next_run_on');
            $table->date('end_on')->nullable();
            $table->unsignedInteger('occurrences_limit')->nullable();
            $table->unsignedInteger('occurrences_run')->default(0);
            // A run that only drafts the document leaves the merchant one click
            // from deleting it; auto-issue is the default because the point of
            // recurring billing is that nobody has to remember it.
            $table->boolean('auto_issue')->default(true);
            $table->string('status', 12)->default('active');
            $table->date('last_run_on')->nullable();
            $table->foreignId('last_document_id')->nullable()->constrained('accounting_documents')->nullOnDelete();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'status', 'next_run_on']);
            $table->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_recurring_rules');
    }
};
