<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A tax period is a filing, not a view.
 *
 * The figures are read off the tax liability account and frozen when the period
 * is filed, because a return that shifts afterwards is worthless as evidence.
 * Refiling is allowed — a real business corrects itself — but it is visible:
 * `filings` counts how many times this period has been submitted and
 * `reported_tax` keeps what the previous filing said, so an amendment can be
 * named rather than hidden inside an overwritten row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('accounting_tax_periods')) {
            return;
        }

        Schema::connection('business')->create('accounting_tax_periods', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->date('start_on');
            $table->date('end_on');
            $table->bigInteger('output_tax')->default(0);
            $table->bigInteger('input_tax')->default(0);
            $table->bigInteger('net_due')->default(0);
            $table->string('currency', 3)->default('ATT');
            $table->string('status', 12)->default('open');
            $table->date('filed_on')->nullable();
            $table->string('filing_reference', 80)->nullable();
            $table->bigInteger('reported_tax')->nullable();
            $table->unsignedInteger('filings')->default(0);
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('filed_by')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'start_on', 'end_on']);
            $table->index(['workspace_id', 'status', 'end_on']);
            $table->index('filed_by');
            $table->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_tax_periods');
    }
};
