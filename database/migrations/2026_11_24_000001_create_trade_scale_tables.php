<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trade v2 phase 4: search/risk/compliance and quality operations. These
 * tables record screening evidence, risk flags, sample dispatches, inspection
 * work and provider-signed contracts. They never move wallet funds; monetary
 * settlement stays in the order/escrow services.
 */
return new class extends Migration
{
    private bool $mysql = false;

    public function up(): void
    {
        $this->mysql = DB::connection()->getDriverName() === 'mysql';

        $this->createFxRates();
        $this->createSanctionsEntries();
        $this->createScreeningResults();
        $this->createRiskFlags();
        $this->createSampleRequests();
        $this->createInspectionProviders();
        $this->createInspections();
        $this->createSignatureRequests();

        if ($this->mysql) {
            $this->addMysqlConstraints();
        }
    }

    public function down(): void
    {
        // Forward-only: screening, risk and signature rows are compliance
        // evidence. Restore from a backup instead of dropping them.
    }

    private function createFxRates(): void
    {
        Schema::create('trade_fx_rates', function (Blueprint $table) {
            $table->id();
            $table->char('base_currency', 3);
            $table->char('quote_currency', 3);
            $table->decimal('rate', 20, 10);
            $table->string('source', 40)->default('manual');
            $table->dateTime('effective_at');
            $table->dateTime('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['base_currency', 'quote_currency', 'effective_at'], 'uq_trade_fx_rate');
        });
    }

    private function createSanctionsEntries(): void
    {
        Schema::create('trade_sanctions_entries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('normalized_name', 200);
            $table->json('aliases')->nullable();
            $table->char('country_code', 2)->nullable();
            $table->string('list_source', 80)->default('internal');
            $table->string('reference', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['normalized_name', 'is_active'], 'idx_trade_sanctions_name');
            $table->index('country_code', 'idx_trade_sanctions_country');
        });
    }

    private function createScreeningResults(): void
    {
        Schema::create('trade_screening_results', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 120);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('organization_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->foreignId('matched_entry_id')->nullable()->constrained('trade_sanctions_entries')->nullOnDelete();
            $table->string('status', 20)->default('clear');
            $table->unsignedTinyInteger('score')->default(0);
            $table->foreignId('screened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('screened_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id'], 'idx_trade_screening_subject');
            $table->index(['organization_id', 'status'], 'idx_trade_screening_org');
        });
    }

    private function createRiskFlags(): void
    {
        Schema::create('trade_risk_flags', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 120);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('organization_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->string('signal', 40);
            $table->string('severity', 12)->default('low');
            $table->string('status', 12)->default('open');
            $table->json('details')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'status'], 'idx_trade_risk_subject');
            $table->index(['status', 'severity'], 'idx_trade_risk_queue');
        });
    }

    private function createSampleRequests(): void
    {
        Schema::create('trade_sample_requests', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('buyer_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('supplier_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('trade_products')->nullOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('title', 200);
            $table->unsignedBigInteger('quantity');
            $table->string('unit', 30)->nullable();
            $table->unsignedBigInteger('sample_price')->default(0);
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->string('status', 20)->default('requested');
            $table->string('shipping_address', 500)->nullable();
            $table->string('carrier', 80)->nullable();
            $table->string('tracking_number', 120)->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note', 500)->nullable();
            $table->dateTime('shipped_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['buyer_org_id', 'status'], 'idx_trade_samples_buyer');
            $table->index(['supplier_org_id', 'status'], 'idx_trade_samples_supplier');
        });
    }

    private function createInspectionProviders(): void
    {
        Schema::create('trade_inspection_providers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained('trade_organizations')->restrictOnDelete();
            $table->string('name', 160);
            $table->json('coverage')->nullable();
            $table->unsignedBigInteger('base_fee')->default(0);
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    private function createInspections(): void
    {
        Schema::create('trade_inspections', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('order_id')->constrained('trade_orders')->restrictOnDelete();
            $table->foreignId('provider_id')->constrained('trade_inspection_providers')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('scope', 500);
            $table->string('status', 20)->default('requested');
            $table->string('result', 20)->nullable();
            $table->unsignedBigInteger('fee')->default(0);
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->dateTime('scheduled_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->foreignId('report_document_id')->nullable()->constrained('trade_documents')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status'], 'idx_trade_inspections_order');
            $table->index(['provider_id', 'status'], 'idx_trade_inspections_provider');
        });
    }

    private function createSignatureRequests(): void
    {
        Schema::create('trade_signature_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained('trade_contracts')->restrictOnDelete();
            $table->string('provider', 40)->default('internal');
            $table->string('provider_reference', 120)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('signer_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('signer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('document_hash', 64)->nullable();
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->dateTime('signed_at')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_reference'], 'uq_trade_signature_reference');
            $table->index(['contract_id', 'status'], 'idx_trade_signatures_contract');
        });
    }

    private function addMysqlConstraints(): void
    {
        DB::statement("ALTER TABLE trade_fx_rates
            ADD CONSTRAINT chk_trade_fx_pair CHECK (base_currency <> quote_currency),
            ADD CONSTRAINT chk_trade_fx_rate CHECK (rate > 0)");

        DB::statement("ALTER TABLE trade_screening_results
            ADD CONSTRAINT chk_trade_screening_status CHECK (status IN ('clear', 'potential_match', 'confirmed', 'error'))");

        DB::statement("ALTER TABLE trade_risk_flags
            ADD CONSTRAINT chk_trade_risk_severity CHECK (severity IN ('low', 'medium', 'high', 'critical')),
            ADD CONSTRAINT chk_trade_risk_status CHECK (status IN ('open', 'cleared', 'confirmed'))");

        DB::statement("ALTER TABLE trade_sample_requests
            ADD CONSTRAINT chk_trade_samples_status CHECK (status IN ('requested', 'approved', 'rejected', 'shipped', 'delivered', 'accepted', 'cancelled'))");

        DB::statement("ALTER TABLE trade_inspections
            ADD CONSTRAINT chk_trade_inspections_status CHECK (status IN ('requested', 'scheduled', 'in_progress', 'passed', 'failed', 'cancelled')),
            ADD CONSTRAINT chk_trade_inspections_result CHECK (result IS NULL OR result IN ('pass', 'fail', 'conditional'))");

        DB::statement("ALTER TABLE trade_signature_requests
            ADD CONSTRAINT chk_trade_signatures_status CHECK (status IN ('pending', 'sent', 'signed', 'declined', 'failed', 'cancelled'))");
    }
};
