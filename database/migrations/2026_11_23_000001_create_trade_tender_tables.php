<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trade v2 phase 3: G2B tenders (lots, sealed bids, evaluations, Q&A) and G2G
 * ceiling agreements. Bids stay sealed until the tender is opened; amounts are
 * snapshotted onto the resulting contract and PO, never recomputed later.
 */
return new class extends Migration
{
    private bool $mysql = false;

    public function up(): void
    {
        $this->mysql = DB::connection()->getDriverName() === 'mysql';

        $this->createTenders();
        $this->createTenderLots();
        $this->createTenderBids();
        $this->createTenderBidItems();
        $this->createTenderEvaluations();
        $this->createTenderClarifications();
        $this->createG2gAgreements();
        $this->extendOrders();

        if ($this->mysql) {
            $this->addMysqlConstraints();
        }
    }

    public function down(): void
    {
        // Forward-only: awards, sealed bids and purchase orders are official
        // procurement records. Restore from a backup instead of rolling back.
    }

    private function createTenders(): void
    {
        Schema::create('trade_tenders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('agency_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title', 200);
            $table->longText('description')->nullable();
            $table->string('method', 12)->default('open');
            $table->string('category', 40)->default('other');
            $table->unsignedBigInteger('budget')->default(0);
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->dateTime('submission_deadline_at');
            $table->dateTime('opening_at');
            $table->timestamp('evaluation_deadline_at')->nullable();
            $table->string('evaluation_method', 20)->default('weighted_score');
            $table->json('evaluation_criteria')->nullable();
            $table->json('eligibility')->nullable();
            $table->boolean('requires_bid_bond')->default(false);
            $table->unsignedBigInteger('bid_bond_amount')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedBigInteger('awarded_bid_id')->nullable();
            $table->timestamp('awarded_at')->nullable();
            $table->foreignId('awarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['agency_org_id', 'status']);
            $table->index(['status', 'submission_deadline_at']);
            $table->index(['category', 'status']);
        });
    }

    private function createTenderLots(): void
    {
        Schema::create('trade_tender_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tender_id')->constrained('trade_tenders')->cascadeOnDelete();
            $table->unsignedSmallInteger('lot_no');
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('quantity');
            $table->string('unit', 30)->nullable();
            $table->unsignedBigInteger('budget')->nullable();
            $table->json('specs')->nullable();
            $table->timestamp('delivery_at')->nullable();
            $table->timestamps();

            $table->unique(['tender_id', 'lot_no']);
        });
    }

    private function createTenderBids(): void
    {
        Schema::create('trade_tender_bids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tender_id')->constrained('trade_tenders')->cascadeOnDelete();
            $table->foreignId('supplier_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('draft');
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->string('bid_bond_status', 16)->default('none');
            $table->decimal('technical_score', 5, 2)->nullable();
            $table->decimal('financial_score', 5, 2)->nullable();
            $table->decimal('total_score', 5, 2)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdraw_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tender_id', 'supplier_org_id']);
            $table->index(['tender_id', 'status']);
            $table->index(['supplier_org_id', 'status']);
        });
    }

    private function createTenderBidItems(): void
    {
        Schema::create('trade_tender_bid_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bid_id')->constrained('trade_tender_bids')->cascadeOnDelete();
            $table->foreignId('lot_id')->constrained('trade_tender_lots')->cascadeOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('line_total');
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->json('specs')->nullable();
            $table->timestamps();

            $table->unique(['bid_id', 'lot_id']);
        });
    }

    private function createTenderEvaluations(): void
    {
        Schema::create('trade_tender_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tender_id')->constrained('trade_tenders')->cascadeOnDelete();
            $table->foreignId('bid_id')->constrained('trade_tender_bids')->cascadeOnDelete();
            $table->foreignId('committee_user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('technical_score', 5, 2)->default(0);
            $table->decimal('financial_score', 5, 2)->nullable();
            $table->text('comments')->nullable();
            $table->boolean('conflict_declared')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['bid_id', 'committee_user_id'], 'uq_trade_tender_evaluations_member');
            $table->index('tender_id');
        });
    }

    private function createTenderClarifications(): void
    {
        Schema::create('trade_tender_clarifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tender_id')->constrained('trade_tenders')->cascadeOnDelete();
            $table->foreignId('asked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('asked_by_org_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->text('question');
            $table->text('answer')->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->boolean('is_public')->default(true);
            $table->timestamps();

            $table->index(['tender_id', 'created_at']);
        });
    }

    private function createG2gAgreements(): void
    {
        Schema::create('trade_g2g_agreements', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('buyer_agency_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('seller_agency_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->string('title', 200);
            $table->longText('description')->nullable();
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->unsignedBigInteger('ceiling_amount');
            $table->unsignedBigInteger('consumed_amount')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedSmallInteger('version')->default(1);
            $table->unsignedBigInteger('supersedes_agreement_id')->nullable();
            $table->foreignId('contract_id')->nullable()->constrained('trade_contracts')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('buyer_approved_at')->nullable();
            $table->foreignId('buyer_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('seller_approved_at')->nullable();
            $table->foreignId('seller_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['buyer_agency_org_id', 'status'], 'idx_trade_g2g_buyer');
            $table->index(['seller_agency_org_id', 'status'], 'idx_trade_g2g_seller');
        });
    }

    private function extendOrders(): void
    {
        Schema::table('trade_orders', function (Blueprint $table) {
            $table->timestamp('counterparty_approved_at')->nullable();
            $table->unsignedBigInteger('counterparty_approved_by')->nullable();
            $table->timestamp('grn_recorded_at')->nullable();
            $table->string('treasury_reference', 120)->nullable();
            $table->timestamp('treasury_paid_at')->nullable();
        });
    }

    private function addMysqlConstraints(): void
    {
        DB::statement('ALTER TABLE trade_tenders
            ADD CONSTRAINT chk_trade_tenders_method CHECK (method IN (\'open\', \'limited\', \'direct\')),
            ADD CONSTRAINT chk_trade_tenders_status CHECK (status IN (\'draft\', \'published\', \'closed\', \'evaluating\', \'awarded\', \'cancelled\', \'failed\')),
            ADD CONSTRAINT chk_trade_tenders_evaluation CHECK (evaluation_method IN (\'lowest_price\', \'weighted_score\')),
            ADD CONSTRAINT chk_trade_tenders_dates CHECK (opening_at >= submission_deadline_at)');

        DB::statement('ALTER TABLE trade_tender_bids
            ADD CONSTRAINT chk_trade_tender_bids_status CHECK (status IN (\'draft\', \'submitted\', \'withdrawn\', \'disqualified\', \'shortlisted\', \'won\', \'lost\')),
            ADD CONSTRAINT chk_trade_tender_bids_bond CHECK (bid_bond_status IN (\'none\', \'required\', \'submitted\', \'verified\', \'refunded\', \'forfeited\'))');

        DB::statement('ALTER TABLE trade_tenders
            ADD CONSTRAINT fk_trade_tenders_awarded_bid FOREIGN KEY (awarded_bid_id) REFERENCES trade_tender_bids (id) ON DELETE SET NULL');

        DB::statement('ALTER TABLE trade_g2g_agreements
            ADD CONSTRAINT fk_trade_g2g_supersedes FOREIGN KEY (supersedes_agreement_id) REFERENCES trade_g2g_agreements (id) ON DELETE SET NULL,
            ADD CONSTRAINT chk_trade_g2g_parties CHECK (buyer_agency_org_id <> seller_agency_org_id),
            ADD CONSTRAINT chk_trade_g2g_status CHECK (status IN (\'draft\', \'active\', \'suspended\', \'expired\', \'terminated\')),
            ADD CONSTRAINT chk_trade_g2g_ceiling CHECK (consumed_amount <= ceiling_amount)');

        DB::statement('ALTER TABLE trade_orders
            ADD CONSTRAINT fk_trade_orders_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE SET NULL,
            ADD CONSTRAINT fk_trade_orders_tender_bid FOREIGN KEY (tender_bid_id) REFERENCES trade_tender_bids (id) ON DELETE SET NULL,
            ADD CONSTRAINT fk_trade_orders_g2g_agreement FOREIGN KEY (g2g_agreement_id) REFERENCES trade_g2g_agreements (id) ON DELETE SET NULL,
            ADD CONSTRAINT fk_trade_orders_counterparty_approver FOREIGN KEY (counterparty_approved_by) REFERENCES users (id) ON DELETE SET NULL');

        DB::statement('ALTER TABLE trade_documents
            ADD CONSTRAINT fk_trade_documents_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE SET NULL');

        foreach ([
            'trade_orders' => ['tender_id', 'tender_bid_id', 'g2g_agreement_id'],
            'trade_documents' => ['tender_id'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("CREATE INDEX {$table}_{$column}_index ON {$table} ({$column})");
            }
        }
    }
};
