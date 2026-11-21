<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trade v2 phase 2: orders, escrow, contracts, shipments, disputes and
 * reviews. Financial movements still post through WalletService; these tables
 * only snapshot and audit the trade-specific state.
 *
 * Phase 3 tables (trade_tenders, trade_g2g_agreements) do not exist yet, so
 * the tender/agreement columns are plain nullable integers and gain their
 * foreign keys in the phase 3 migration.
 */
return new class extends Migration
{
    private bool $mysql = false;

    public function up(): void
    {
        $this->mysql = DB::connection()->getDriverName() === 'mysql';

        $this->createContracts();
        $this->createOrders();
        $this->createOrderItems();
        $this->createOrderMilestones();
        $this->createEscrowHolds();
        $this->createEscrowEntries();
        $this->createShipments();
        $this->createDisputes();
        $this->createDisputeEvidence();
        $this->createDocuments();
        $this->createReviews();

        if ($this->mysql) {
            $this->addMysqlConstraints();
        }
    }

    public function down(): void
    {
        // Forward-only: paid orders, escrow movements and dispute evidence are
        // financial records. Restore from a backup instead of rolling back.
    }

    private function createContracts(): void
    {
        Schema::create('trade_contracts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('type', 20)->default('sales');
            $table->string('status', 20)->default('draft');
            $table->foreignId('buyer_org_id')->nullable()->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('seller_org_id')->nullable()->constrained('trade_organizations')->restrictOnDelete();
            $table->string('source_type', 20)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->unsignedBigInteger('value')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->longText('terms')->nullable();
            $table->string('buyer_signer_name', 160)->nullable();
            $table->timestamp('buyer_signed_at')->nullable();
            $table->foreignId('buyer_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('seller_signer_name', 160)->nullable();
            $table->timestamp('seller_signed_at')->nullable();
            $table->foreignId('seller_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('signature_hash', 64)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['buyer_org_id', 'status']);
            $table->index(['seller_org_id', 'status']);
            $table->index(['source_type', 'source_id']);
        });
    }

    private function createOrders(): void
    {
        Schema::create('trade_orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('mode', 8)->default('b2b');
            $table->foreignId('buyer_org_id')->nullable()->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('seller_org_id')->nullable()->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('buyer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('seller_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source_type', 16)->default('manual');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('quote_id')->nullable()->constrained('trade_quotes')->restrictOnDelete();
            $table->unsignedBigInteger('tender_id')->nullable();
            $table->unsignedBigInteger('tender_bid_id')->nullable();
            $table->unsignedBigInteger('g2g_agreement_id')->nullable();
            $table->foreignId('contract_id')->nullable()->constrained('trade_contracts')->nullOnDelete();
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->decimal('fx_rate', 18, 8)->default(1);
            $table->char('settlement_currency', 3)->default('ATT');
            $table->unsignedBigInteger('settlement_amount')->default(0);
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('shipping_fee')->default(0);
            $table->unsignedBigInteger('insurance_fee')->default(0);
            $table->unsignedBigInteger('inspection_fee')->default(0);
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('deposit_amount')->default(0);
            $table->unsignedBigInteger('balance_amount')->default(0);
            $table->unsignedSmallInteger('commission_bps')->default(0);
            $table->unsignedBigInteger('commission_amount')->default(0);
            $table->string('incoterm', 8)->nullable();
            $table->string('payment_terms', 255)->nullable();
            $table->string('shipping_method', 12)->nullable();
            $table->char('destination_country', 2)->nullable();
            $table->string('destination_city', 120)->nullable();
            $table->string('destination_address', 500)->nullable();
            $table->string('status', 20)->default('pending_approval');
            $table->string('payment_status', 20)->default('unpaid');
            $table->string('escrow_status', 20)->default('none');
            $table->boolean('requires_approval')->default(false);
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('placed_at')->nullable();
            $table->timestamp('funded_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expected_ship_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique('quote_id');
            $table->index(['buyer_org_id', 'status', 'created_at']);
            $table->index(['seller_org_id', 'status', 'created_at']);
            $table->index(['buyer_user_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    private function createOrderItems(): void
    {
        Schema::create('trade_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('trade_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('trade_products')->nullOnDelete();
            $table->foreignId('quote_item_id')->nullable()->constrained('trade_quote_items')->nullOnDelete();
            $table->unsignedSmallInteger('line_no')->default(1);
            $table->string('name', 180);
            $table->string('sku', 80)->nullable();
            $table->text('description')->nullable();
            $table->json('specs')->nullable();
            $table->unsignedBigInteger('quantity');
            $table->string('unit', 30)->nullable();
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('line_total');
            $table->string('hs_code', 20)->nullable();
            $table->char('origin_country', 2)->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'line_no']);
            $table->index('product_id');
        });
    }

    private function createOrderMilestones(): void
    {
        Schema::create('trade_order_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('trade_orders')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence')->default(1);
            $table->string('milestone_key', 20)->default('custom');
            $table->string('title', 180);
            $table->unsignedSmallInteger('percent_bps')->default(0);
            $table->unsignedBigInteger('amount')->default(0);
            $table->timestamp('due_at')->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('evidence')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'sequence']);
            $table->index(['status', 'due_at']);
        });
    }

    private function createEscrowHolds(): void
    {
        Schema::create('trade_escrow_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('trade_orders')->restrictOnDelete();
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('released_amount')->default(0);
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->char('settlement_currency', 3)->default('ATT');
            $table->unsignedBigInteger('settlement_amount')->default(0);
            $table->unsignedSmallInteger('commission_bps')->default(0);
            $table->unsignedBigInteger('commission_amount')->default(0);
            $table->string('status', 20)->default('pending');
            $table->foreignId('funding_payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->timestamp('funded_at')->nullable();
            $table->timestamp('auto_release_at')->nullable();
            $table->timestamp('frozen_at')->nullable();
            $table->string('freeze_reason', 500)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique('order_id');
            $table->index(['status', 'auto_release_at']);
        });
    }

    private function createEscrowEntries(): void
    {
        Schema::create('trade_escrow_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hold_id')->constrained('trade_escrow_holds')->restrictOnDelete();
            $table->string('type', 16);
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('settlement_amount')->default(0);
            $table->foreignId('milestone_id')->nullable()->constrained('trade_order_milestones')->nullOnDelete();
            $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['hold_id', 'created_at']);
        });
    }

    private function createShipments(): void
    {
        Schema::create('trade_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('trade_orders')->cascadeOnDelete();
            $table->string('carrier', 120)->nullable();
            $table->string('mode', 12)->default('land');
            $table->string('tracking_number', 120)->nullable();
            $table->string('booking_no', 120)->nullable();
            $table->string('container_no', 120)->nullable();
            $table->string('port_of_loading', 120)->nullable();
            $table->string('port_of_discharge', 120)->nullable();
            $table->timestamp('etd')->nullable();
            $table->timestamp('eta')->nullable();
            $table->timestamp('actual_departure_at')->nullable();
            $table->timestamp('actual_arrival_at')->nullable();
            $table->string('status', 16)->default('booked');
            $table->string('exception_note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index('tracking_number');
        });
    }

    private function createDisputes(): void
    {
        Schema::create('trade_disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('trade_orders')->restrictOnDelete();
            $table->foreignId('opened_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('opened_by_org_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->foreignId('against_org_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->string('reason_code', 24)->default('other');
            $table->longText('description')->nullable();
            $table->unsignedBigInteger('claimed_amount')->nullable();
            $table->string('status', 24)->default('open');
            $table->string('resolution', 24)->nullable();
            $table->text('resolution_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('escrow_frozen_at')->nullable();
            $table->timestamp('sla_due_at')->nullable();

            // MySQL fills this with a generated column below; SQLite uses a
            // plain nullable column so the unique index still blocks a second
            // open dispute while allowing many resolved ones.
            if (! $this->mysql) {
                $table->unsignedBigInteger('open_order_id')->nullable();
            }

            $table->timestamps();

            $table->index(['order_id', 'created_at']);
            $table->index(['status', 'sla_due_at']);
            $table->index(['against_org_id', 'status']);

            if (! $this->mysql) {
                $table->unique('open_order_id');
            }
        });
    }

    private function createDisputeEvidence(): void
    {
        Schema::create('trade_dispute_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispute_id')->constrained('trade_disputes')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('type', 12)->default('text');
            $table->text('body')->nullable();
            $table->string('file_path', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['dispute_id', 'created_at']);
        });
    }

    private function createDocuments(): void
    {
        Schema::create('trade_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('trade_orders')->cascadeOnDelete();
            $table->foreignId('contract_id')->nullable()->constrained('trade_contracts')->cascadeOnDelete();
            $table->unsignedBigInteger('tender_id')->nullable();
            $table->foreignId('dispute_id')->nullable()->constrained('trade_disputes')->cascadeOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 32)->default('other');
            $table->string('title', 180);
            $table->string('disk', 40)->default('private');
            $table->string('file_path', 500);
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('visibility', 12)->default('parties');
            $table->string('status', 16)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'type']);
            $table->index('contract_id');
            $table->index('dispute_id');
            $table->index('organization_id');
        });
    }

    private function createReviews(): void
    {
        Schema::create('trade_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('trade_orders')->cascadeOnDelete();
            $table->foreignId('reviewer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewer_org_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->foreignId('reviewee_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->unsignedTinyInteger('quality_rating')->nullable();
            $table->unsignedTinyInteger('communication_rating')->nullable();
            $table->unsignedTinyInteger('shipping_rating')->nullable();
            $table->unsignedTinyInteger('service_rating')->nullable();
            $table->text('body')->nullable();
            $table->text('reply_body')->nullable();
            $table->foreignId('replied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('replied_at')->nullable();
            $table->boolean('is_hidden')->default(false);
            $table->string('hidden_reason', 255)->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['order_id', 'reviewer_user_id']);
            $table->index(['reviewee_org_id', 'is_hidden', 'created_at']);
        });
    }

    private function addMysqlConstraints(): void
    {
        DB::statement("ALTER TABLE trade_contracts
            ADD CONSTRAINT chk_trade_contracts_type CHECK (type IN ('sales', 'framework', 'g2g', 'tender_award')),
            ADD CONSTRAINT chk_trade_contracts_status CHECK (status IN ('draft', 'pending_signature', 'active', 'amended', 'completed', 'terminated'))");

        DB::statement("ALTER TABLE trade_orders
            ADD CONSTRAINT chk_trade_orders_mode CHECK (mode IN ('b2c', 'b2b', 'g2b', 'g2g')),
            ADD CONSTRAINT chk_trade_orders_source CHECK (source_type IN ('product', 'listing', 'quote', 'tender', 'agreement', 'manual')),
            ADD CONSTRAINT chk_trade_orders_status CHECK (status IN ('pending_approval', 'pending_payment', 'funded', 'processing', 'ready_to_ship', 'shipped', 'delivered', 'accepted', 'completed', 'disputed', 'cancelled', 'refunded')),
            ADD CONSTRAINT chk_trade_orders_payment CHECK (payment_status IN ('unpaid', 'deposit_paid', 'funded', 'released', 'refunded', 'paid_external')),
            ADD CONSTRAINT chk_trade_orders_escrow CHECK (escrow_status IN ('none', 'funded', 'partially_released', 'released', 'frozen', 'refunded')),
            ADD CONSTRAINT chk_trade_orders_commission CHECK (commission_bps <= 10000),
            ADD CONSTRAINT chk_trade_orders_totals CHECK (total >= discount_total)");

        DB::statement("ALTER TABLE trade_order_milestones
            ADD CONSTRAINT chk_trade_order_milestones_key CHECK (milestone_key IN ('deposit', 'sample', 'production', 'inspection', 'shipping', 'delivery', 'custom')),
            ADD CONSTRAINT chk_trade_order_milestones_status CHECK (status IN ('pending', 'due', 'completed', 'waived', 'overdue')),
            ADD CONSTRAINT chk_trade_order_milestones_percent CHECK (percent_bps <= 10000)");

        DB::statement("ALTER TABLE trade_escrow_holds
            ADD CONSTRAINT chk_trade_escrow_holds_status CHECK (status IN ('pending', 'funded', 'partially_released', 'released', 'refunded', 'frozen')),
            ADD CONSTRAINT chk_trade_escrow_holds_totals CHECK (released_amount + refunded_amount <= amount)");

        DB::statement("ALTER TABLE trade_escrow_entries
            ADD CONSTRAINT chk_trade_escrow_entries_type CHECK (type IN ('fund', 'release', 'refund', 'commission', 'adjustment'))");

        DB::statement("ALTER TABLE trade_shipments
            ADD CONSTRAINT chk_trade_shipments_mode CHECK (mode IN ('sea', 'air', 'land', 'rail', 'courier')),
            ADD CONSTRAINT chk_trade_shipments_status CHECK (status IN ('booked', 'in_transit', 'arrived', 'customs', 'delivered', 'exception'))");

        DB::statement("ALTER TABLE trade_disputes
            ADD COLUMN open_order_id BIGINT UNSIGNED GENERATED ALWAYS AS (
                CASE WHEN status IN ('open', 'under_review', 'awaiting_seller', 'awaiting_buyer')
                     THEN order_id END
            ) STORED,
            ADD UNIQUE KEY uq_trade_disputes_open_order (open_order_id),
            ADD CONSTRAINT chk_trade_disputes_reason CHECK (reason_code IN ('quality', 'quantity', 'late_delivery', 'damage', 'not_as_described', 'payment', 'other')),
            ADD CONSTRAINT chk_trade_disputes_status CHECK (status IN ('open', 'under_review', 'awaiting_seller', 'awaiting_buyer', 'resolved_refund', 'resolved_release', 'resolved_split', 'closed', 'cancelled')),
            ADD CONSTRAINT chk_trade_disputes_resolution CHECK (resolution IS NULL OR resolution IN ('refund', 'release', 'split'))");

        DB::statement("ALTER TABLE trade_dispute_evidence
            ADD CONSTRAINT chk_trade_dispute_evidence_type CHECK (type IN ('text', 'photo', 'document'))");

        DB::statement("ALTER TABLE trade_documents
            ADD CONSTRAINT chk_trade_documents_visibility CHECK (visibility IN ('parties', 'buyer', 'seller', 'committee', 'admin')),
            ADD CONSTRAINT chk_trade_documents_status CHECK (status IN ('pending', 'approved', 'rejected', 'expired'))");

        DB::statement("ALTER TABLE trade_reviews
            ADD CONSTRAINT chk_trade_reviews_rating CHECK (rating BETWEEN 1 AND 5),
            ADD CONSTRAINT chk_trade_reviews_quality CHECK (quality_rating IS NULL OR quality_rating BETWEEN 1 AND 5),
            ADD CONSTRAINT chk_trade_reviews_communication CHECK (communication_rating IS NULL OR communication_rating BETWEEN 1 AND 5),
            ADD CONSTRAINT chk_trade_reviews_shipping CHECK (shipping_rating IS NULL OR shipping_rating BETWEEN 1 AND 5),
            ADD CONSTRAINT chk_trade_reviews_service CHECK (service_rating IS NULL OR service_rating BETWEEN 1 AND 5)");
    }
};
