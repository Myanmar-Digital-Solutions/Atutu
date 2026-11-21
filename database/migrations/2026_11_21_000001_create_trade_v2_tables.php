<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trade v2 phase 1: organizations, KYB, supplier profiles, catalog, RFQs,
 * quotations, negotiations, favorites and the audit trail.
 *
 * The profile data is deliberately additive: the legacy spot board
 * (trade_listings + trade_inquiries) keeps working untouched.
 */
return new class extends Migration
{
    private bool $mysql = false;

    public function up(): void
    {
        $this->mysql = DB::connection()->getDriverName() === 'mysql';

        $this->createOrganizations();
        $this->createOrganizationMembers();
        $this->createCategories();
        $this->createVerifications();
        $this->createSupplierProfiles();
        $this->createProducts();
        $this->createProductTiers();
        $this->createRfqs();
        $this->createRfqItems();
        $this->createRfqInvites();
        $this->createQuotes();
        $this->createQuoteItems();
        $this->createNegotiations();
        $this->createNegotiationOffers();
        $this->createFavorites();
        $this->createAuditEvents();

        $this->extendSpotBoard();

        if ($this->mysql) {
            $this->addMysqlConstraints();
        }
    }

    public function down(): void
    {
        // Forward-only by design: financial and audit rows must not disappear
        // through a rollback. Restore from a backup instead.
    }

    private function createOrganizations(): void
    {
        Schema::create('trade_organizations', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16)->default('company');
            $table->string('name', 180);
            $table->string('legal_name', 255)->nullable();
            $table->string('slug', 200)->unique();
            $table->char('country_code', 2)->default('MM');
            $table->string('registration_no', 80)->nullable();
            $table->string('tax_id', 80)->nullable();
            $table->string('trade_license_no', 80)->nullable();
            $table->string('gov_agency_code', 40)->nullable();
            $table->string('gov_level', 20)->nullable();
            $table->unsignedSmallInteger('established_year')->nullable();
            $table->string('website', 255)->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->text('description')->nullable();
            $table->string('address', 255)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('region', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email', 160)->nullable();
            $table->string('employee_count_band', 20)->nullable();
            $table->string('annual_revenue_band', 20)->nullable();
            $table->string('verification_status', 20)->default('unverified');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->string('tier', 20)->default('standard');
            $table->string('status', 20)->default('active');
            $table->unsignedSmallInteger('commission_bps_override')->nullable();
            $table->boolean('require_order_approval')->default(false);
            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->unsignedInteger('rating_count')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedSmallInteger('response_rate_bps')->nullable();
            $table->foreignId('business_id')->nullable()->constrained('businesses')->nullOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['kind', 'verification_status']);
            $table->index('country_code');
            $table->index(['tier', 'rating_avg']);
        });
    }

    private function createOrganizationMembers(): void
    {
        Schema::create('trade_organization_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('trade_organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('viewer');
            $table->string('title', 120)->nullable();
            $table->json('capabilities')->nullable();
            $table->string('status', 16)->default('invited');
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id']);
            $table->index(['user_id', 'status']);
            $table->index(['organization_id', 'role']);
        });
    }

    private function createCategories(): void
    {
        Schema::create('trade_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('trade_categories')->nullOnDelete();
            $table->string('slug', 80)->unique();
            $table->string('name_en', 120);
            $table->string('name_my', 120)->nullable();
            $table->string('icon', 80)->nullable();
            $table->string('applies_to', 16)->default('all');
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['applies_to', 'is_active', 'position']);
        });

        $now = now();

        DB::table('trade_categories')->insert([
            ['slug' => 'agriculture', 'name_en' => 'Agriculture', 'name_my' => 'စိုက်ပျိုးရေး', 'applies_to' => 'all', 'position' => 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'food', 'name_en' => 'Food & Beverage', 'name_my' => 'အစားအသောက်', 'applies_to' => 'all', 'position' => 20, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'industrial', 'name_en' => 'Industrial Supplies', 'name_my' => 'စက်မှုပစ္စည်း', 'applies_to' => 'all', 'position' => 30, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'raw_materials', 'name_en' => 'Raw Materials', 'name_my' => 'ကုန်ကြမ်း', 'applies_to' => 'all', 'position' => 40, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'machinery', 'name_en' => 'Machinery & Equipment', 'name_my' => 'စက်ပစ္စည်း', 'applies_to' => 'all', 'position' => 50, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'electronics', 'name_en' => 'Electronics', 'name_my' => 'အီလက်ထရောနစ်', 'applies_to' => 'all', 'position' => 60, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'textiles', 'name_en' => 'Textiles & Garments', 'name_my' => 'အထည်အလိပ်', 'applies_to' => 'all', 'position' => 70, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'construction', 'name_en' => 'Construction', 'name_my' => 'ဆောက်လုပ်ရေး', 'applies_to' => 'all', 'position' => 80, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'logistics', 'name_en' => 'Logistics', 'name_my' => 'သယ်ယူပို့ဆောင်ရေး', 'applies_to' => 'all', 'position' => 90, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'services', 'name_en' => 'Services & Solutions', 'name_my' => 'ဝန်ဆောင်မှု', 'applies_to' => 'all', 'position' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'other', 'name_en' => 'Other', 'name_my' => 'အခြား', 'applies_to' => 'all', 'position' => 999, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function createVerifications(): void
    {
        Schema::create('trade_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('trade_organizations')->cascadeOnDelete();
            $table->string('level', 20)->default('business');
            $table->string('status', 16)->default('pending');
            $table->json('documents')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    private function createSupplierProfiles(): void
    {
        Schema::create('trade_supplier_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained('trade_organizations')->cascadeOnDelete();
            $table->string('business_type', 24)->default('manufacturer');
            $table->unsignedSmallInteger('year_established')->nullable();
            $table->unsignedInteger('factory_area_sqm')->nullable();
            $table->unsignedInteger('employee_count')->nullable();
            $table->unsignedSmallInteger('production_lines')->nullable();
            $table->json('main_markets')->nullable();
            $table->json('certifications')->nullable();
            $table->string('port_of_loading', 120)->nullable();
            $table->json('incoterms')->nullable();
            $table->json('payment_terms')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->boolean('sample_available')->default(false);
            $table->json('oem_odm')->nullable();
            $table->text('capabilities')->nullable();
            $table->timestamps();

            $table->index('business_type');
        });
    }

    private function createProducts(): void
    {
        Schema::create('trade_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('trade_organizations')->cascadeOnDelete();
            $table->foreignId('shop_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('trade_category_id')->nullable()->constrained('trade_categories')->nullOnDelete();
            $table->string('title', 180);
            $table->string('slug', 200)->unique();
            $table->string('category', 40)->default('other');
            $table->text('description')->nullable();
            $table->string('unit', 30)->nullable();
            $table->unsignedBigInteger('moq')->nullable();
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->unsignedBigInteger('price_min')->nullable();
            $table->unsignedBigInteger('price_max')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->json('incoterms')->nullable();
            $table->string('hs_code', 20)->nullable();
            $table->char('origin_country', 2)->nullable();
            $table->string('port_of_loading', 120)->nullable();
            $table->string('packaging', 255)->nullable();
            $table->json('attributes')->nullable();
            $table->json('images')->nullable();
            $table->json('certifications')->nullable();
            $table->boolean('sample_available')->default(false);
            $table->unsignedBigInteger('sample_price')->nullable();
            $table->string('channel', 8)->default('both');
            $table->string('status', 16)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('views_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['category', 'status']);
            $table->index(['status', 'price_min']);
            $table->index(['status', 'is_featured']);
        });
    }

    private function createProductTiers(): void
    {
        Schema::create('trade_product_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('trade_products')->cascadeOnDelete();
            $table->unsignedBigInteger('min_qty');
            $table->unsignedBigInteger('max_qty')->nullable();
            $table->unsignedBigInteger('unit_price');
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'min_qty']);
            $table->index(['product_id', 'unit_price']);
        });
    }

    private function createRfqs(): void
    {
        Schema::create('trade_rfqs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_org_id')->nullable()->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('buyer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('trade_category_id')->nullable()->constrained('trade_categories')->nullOnDelete();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->string('category', 40)->default('other');
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->char('destination_country', 2)->nullable();
            $table->string('destination_city', 120)->nullable();
            $table->string('incoterm', 8)->nullable();
            $table->json('required_certifications')->nullable();
            $table->boolean('sample_required')->default(false);
            $table->unsignedSmallInteger('required_lead_days')->nullable();
            $table->string('visibility', 12)->default('public');
            $table->timestamp('deadline_at')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedBigInteger('awarded_quote_id')->nullable();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignId('source_listing_id')->nullable()->constrained('trade_listings')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('close_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['buyer_org_id', 'status']);
            $table->index(['visibility', 'status', 'deadline_at']);
            $table->index(['category', 'status']);
        });
    }

    private function createRfqItems(): void
    {
        Schema::create('trade_rfq_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rfq_id')->constrained('trade_rfqs')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no')->default(1);
            $table->string('name', 180);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('quantity');
            $table->string('unit', 30)->nullable();
            $table->unsignedBigInteger('target_unit_price')->nullable();
            $table->json('specs')->nullable();
            $table->timestamps();

            $table->unique(['rfq_id', 'line_no']);
        });
    }

    private function createRfqInvites(): void
    {
        Schema::create('trade_rfq_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rfq_id')->constrained('trade_rfqs')->cascadeOnDelete();
            $table->foreignId('supplier_org_id')->constrained('trade_organizations')->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('invited');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['rfq_id', 'supplier_org_id']);
            $table->index(['supplier_org_id', 'status']);
        });
    }

    private function createQuotes(): void
    {
        Schema::create('trade_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rfq_id')->constrained('trade_rfqs')->cascadeOnDelete();
            $table->foreignId('supplier_org_id')->constrained('trade_organizations')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->string('incoterm', 8)->nullable();
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('shipping_cost')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->string('payment_terms', 255)->nullable();
            $table->boolean('sample_available')->default(false);
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('draft');
            $table->foreignId('supersedes_quote_id')->nullable()->constrained('trade_quotes')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamp('withdrawn_at')->nullable();

            // MySQL uses a generated column (added below); SQLite needs a plain
            // nullable column so the unique index can still guard double awards.
            if (! $this->mysql) {
                $table->unsignedBigInteger('accepted_rfq_id')->nullable();
            }

            $table->timestamps();

            $table->index(['rfq_id', 'status']);
            $table->index(['supplier_org_id', 'status']);
            $table->index(['status', 'valid_until']);

            if (! $this->mysql) {
                $table->unique('accepted_rfq_id');
            }
        });
    }

    private function createQuoteItems(): void
    {
        Schema::create('trade_quote_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('trade_quotes')->cascadeOnDelete();
            $table->foreignId('rfq_item_id')->nullable()->constrained('trade_rfq_items')->nullOnDelete();
            $table->unsignedSmallInteger('line_no')->default(1);
            $table->string('name', 180);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('quantity');
            $table->string('unit', 30)->nullable();
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('line_total');
            $table->json('specs')->nullable();
            $table->timestamps();

            $table->unique(['quote_id', 'line_no']);
        });
    }

    private function createNegotiations(): void
    {
        Schema::create('trade_negotiations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rfq_id')->constrained('trade_rfqs')->cascadeOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('trade_quotes')->nullOnDelete();
            $table->foreignId('buyer_org_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->foreignId('supplier_org_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('subject', 20)->default('price');
            $table->string('status', 16)->default('open');
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('last_offer_id')->nullable();
            $table->unsignedBigInteger('accepted_offer_id')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['rfq_id', 'status']);
            $table->index(['quote_id', 'status']);
            $table->index(['buyer_org_id', 'status']);
            $table->index(['supplier_org_id', 'status']);
        });
    }

    private function createNegotiationOffers(): void
    {
        Schema::create('trade_negotiation_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('negotiation_id')->constrained('trade_negotiations')->cascadeOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('trade_quotes')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->string('side', 8);
            $table->string('type', 20)->default('counter_offer');
            $table->unsignedBigInteger('unit_price')->nullable();
            $table->unsignedBigInteger('quantity')->nullable();
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->string('payment_terms', 255)->nullable();
            $table->string('incoterm', 8)->nullable();
            $table->char('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('currency_exponent')->default(0);
            $table->unsignedBigInteger('total_amount')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['negotiation_id', 'created_at']);
        });
    }

    private function createFavorites(): void
    {
        Schema::create('trade_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->morphs('favoritable');
            $table->timestamps();

            $table->unique(['user_id', 'favoritable_type', 'favoritable_id'], 'trade_favorites_unique');
        });
    }

    private function createAuditEvents(): void
    {
        Schema::create('trade_audit_events', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('organization_id')->nullable()->constrained('trade_organizations')->nullOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role', 20)->nullable();
            $table->string('action', 60);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->char('previous_hash', 64)->nullable();
            $table->char('hash', 64)->unique();
            $table->timestamp('created_at')->nullable();

            $table->index(['subject_type', 'subject_id', 'id']);
            $table->index(['organization_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });
    }

    private function extendSpotBoard(): void
    {
        Schema::table('trade_listings', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('trade_product_id')->nullable();
            $table->boolean('allow_rfq')->default(true);
            $table->string('visibility', 16)->default('public');
            $table->text('terms')->nullable();
            $table->string('lead_type', 24)->nullable();
            $table->unsignedBigInteger('converted_rfq_id')->nullable();

            $table->index('organization_id');
            $table->index('trade_product_id');
            $table->index('lead_type');
        });

        Schema::table('trade_inquiries', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('rfq_id')->nullable();
            $table->unsignedBigInteger('quote_id')->nullable();

            $table->index('organization_id');
            $table->index('rfq_id');
        });

        if (! $this->mysql) {
            return;
        }

        Schema::table('trade_listings', function (Blueprint $table) {
            $table->foreign('organization_id')->references('id')->on('trade_organizations')->nullOnDelete();
            $table->foreign('trade_product_id')->references('id')->on('trade_products')->nullOnDelete();
            $table->foreign('converted_rfq_id')->references('id')->on('trade_rfqs')->nullOnDelete();
        });

        Schema::table('trade_inquiries', function (Blueprint $table) {
            $table->foreign('organization_id')->references('id')->on('trade_organizations')->nullOnDelete();
            $table->foreign('rfq_id')->references('id')->on('trade_rfqs')->nullOnDelete();
            $table->foreign('quote_id')->references('id')->on('trade_quotes')->nullOnDelete();
        });
    }

    private function addMysqlConstraints(): void
    {
        DB::statement("
            ALTER TABLE trade_quotes
            ADD COLUMN accepted_rfq_id BIGINT UNSIGNED
                GENERATED ALWAYS AS (CASE WHEN status = 'accepted' THEN rfq_id END) STORED,
            ADD UNIQUE KEY uq_trade_quotes_accepted_rfq (accepted_rfq_id)
        ");

        DB::statement("
            ALTER TABLE trade_rfqs
            ADD CONSTRAINT fk_trade_rfqs_awarded_quote
                FOREIGN KEY (awarded_quote_id) REFERENCES trade_quotes (id) ON DELETE SET NULL
        ");

        DB::statement("ALTER TABLE trade_listings ADD CONSTRAINT chk_trade_listings_visibility CHECK (visibility IN ('public', 'org_only'))");
        DB::statement("ALTER TABLE trade_organizations ADD CONSTRAINT chk_trade_org_kind CHECK (kind IN ('company', 'government', 'ngo', 'individual'))");
        DB::statement("ALTER TABLE trade_organizations ADD CONSTRAINT chk_trade_org_verification CHECK (verification_status IN ('unverified', 'pending', 'verified', 'rejected', 'expired', 'suspended'))");
        DB::statement("ALTER TABLE trade_organizations ADD CONSTRAINT chk_trade_org_status CHECK (status IN ('active', 'suspended', 'closed'))");
        DB::statement("ALTER TABLE trade_organization_members ADD CONSTRAINT chk_trade_members_role CHECK (role IN ('owner', 'admin', 'sales', 'procurement', 'finance', 'approver', 'viewer'))");
        DB::statement("ALTER TABLE trade_supplier_profiles ADD CONSTRAINT chk_trade_supplier_type CHECK (business_type IN ('manufacturer', 'wholesaler', 'distributor', 'exporter', 'importer', 'trading_company', 'agent', 'cooperative', 'service_provider', 'government_supplier'))");
        DB::statement("ALTER TABLE trade_products ADD CONSTRAINT chk_trade_products_channel CHECK (channel IN ('b2c', 'b2b', 'both'))");
        DB::statement("ALTER TABLE trade_products ADD CONSTRAINT chk_trade_products_status CHECK (status IN ('draft', 'active', 'paused', 'archived'))");
        DB::statement("ALTER TABLE trade_products ADD CONSTRAINT chk_trade_products_price CHECK (price_min IS NULL OR price_max IS NULL OR price_max >= price_min)");
        DB::statement("ALTER TABLE trade_rfqs ADD CONSTRAINT chk_trade_rfqs_visibility CHECK (visibility IN ('public', 'invited'))");
        DB::statement("ALTER TABLE trade_rfqs ADD CONSTRAINT chk_trade_rfqs_status CHECK (status IN ('draft', 'open', 'quoting', 'under_review', 'negotiating', 'awarded', 'rejected', 'closed', 'expired', 'cancelled'))");
        DB::statement("ALTER TABLE trade_quotes ADD CONSTRAINT chk_trade_quotes_status CHECK (status IN ('draft', 'sent', 'revised', 'accepted', 'rejected', 'withdrawn', 'expired'))");
        DB::statement("ALTER TABLE trade_negotiations ADD CONSTRAINT chk_trade_negotiations_status CHECK (status IN ('open', 'counter_offered', 'accepted', 'declined', 'closed'))");
    }
};
