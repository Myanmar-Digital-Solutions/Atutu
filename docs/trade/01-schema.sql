-- =============================================================================
-- Atutu Trade v2 — production schema (MySQL 8.0+ / MariaDB 10.4+)
-- =============================================================================
-- Target database : `atutu`
--
-- Design notes
--   * Money is stored as BIGINT in the minor unit of the listed currency.
--     `currency_exponent` is 0 for ATT, 2 for USD, etc. Settlement into the
--     ATT wallet ledger uses `fx_rate` (DECIMAL(18,8)) and `settlement_amount`.
--   * All datetimes are server-side UTC; the API renders Asia/Yangon.
--   * Existing tables are EXTENDED, not duplicated:
--       trade_listings  -> + organization_id, trade_product_id, allow_rfq, ...
--       trade_inquiries -> + organization_id, rfq_id, quote_id
--       payments        -> subject = trade_escrow_holds (morph)
--       messages        -> type = trade_quote | trade_order | trade_bid | trade_contract
--       conversations   -> one per RFQ / order / tender thread
--       wallets         -> new system account code = 'trade_clearing'
--   * Financial rows are never hard-deleted. Cancellation sets status + timestamps.
--   * Apply after: 2026_11_11_000001_create_trade_tables.php
--   * Down-migration is intentionally omitted: dropping financial columns
--     destroys audit data. Use the forward migration + backup instead.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. trade_organizations
--    Legal entity account. `kind = government` is provisioned by admin only.
--    verification_status: unverified | pending | verified | rejected | expired | suspended
--    tier:                standard | verified | gold | government
--    status:              active | suspended | closed
-- -----------------------------------------------------------------------------
CREATE TABLE trade_organizations (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind                    VARCHAR(16) NOT NULL DEFAULT 'company',
    name                    VARCHAR(180) NOT NULL,
    legal_name              VARCHAR(255) NULL,
    slug                    VARCHAR(200) NOT NULL,
    country_code            CHAR(2) NOT NULL DEFAULT 'MM',
    registration_no         VARCHAR(80) NULL,
    tax_id                  VARCHAR(80) NULL,
    trade_license_no        VARCHAR(80) NULL,
    gov_agency_code         VARCHAR(40) NULL,
    gov_level               VARCHAR(20) NULL,             -- federal | region | state | township | state_owned
    established_year        SMALLINT UNSIGNED NULL,
    website                 VARCHAR(255) NULL,
    logo_url                VARCHAR(500) NULL,
    description             TEXT NULL,
    address                 VARCHAR(255) NULL,
    city                    VARCHAR(120) NULL,
    region                  VARCHAR(120) NULL,
    postal_code             VARCHAR(20) NULL,
    contact_name            VARCHAR(120) NULL,
    contact_phone           VARCHAR(40) NULL,
    contact_email           VARCHAR(160) NULL,
    employee_count_band     VARCHAR(20) NULL,             -- 1-10 | 11-50 | 51-200 | 201-500 | 500+
    annual_revenue_band     VARCHAR(20) NULL,
    verification_status     VARCHAR(20) NOT NULL DEFAULT 'unverified',
    verified_at             DATETIME NULL,
    verification_expires_at DATETIME NULL,
    tier                    VARCHAR(20) NOT NULL DEFAULT 'standard',
    status                  VARCHAR(20) NOT NULL DEFAULT 'active',
    commission_bps_override SMALLINT UNSIGNED NULL,
    require_order_approval  TINYINT(1) NOT NULL DEFAULT 0,
    rating_avg              DECIMAL(3,2) NOT NULL DEFAULT 0.00,
    rating_count            INT UNSIGNED NOT NULL DEFAULT 0,
    orders_count            INT UNSIGNED NOT NULL DEFAULT 0,
    response_rate_bps       SMALLINT UNSIGNED NULL,
    business_id             BIGINT UNSIGNED NULL,         -- optional link to MiniApps business
    vendor_id               BIGINT UNSIGNED NULL,         -- optional link to Shop vendor
    created_by              BIGINT UNSIGNED NULL,
    created_at              DATETIME NULL,
    updated_at              DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_org_slug (slug),
    KEY idx_trade_org_kind_verification (kind, verification_status),
    KEY idx_trade_org_country (country_code),
    KEY idx_trade_org_tier_rating (tier, rating_avg),
    KEY idx_trade_org_business (business_id),
    KEY idx_trade_org_vendor (vendor_id),
    CONSTRAINT fk_trade_org_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_org_vendor FOREIGN KEY (vendor_id) REFERENCES vendors (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_org_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_org_kind CHECK (kind IN ('company', 'government', 'ngo', 'individual')),
    CONSTRAINT chk_trade_org_verification CHECK (verification_status IN ('unverified', 'pending', 'verified', 'rejected', 'expired', 'suspended')),
    CONSTRAINT chk_trade_org_status CHECK (status IN ('active', 'suspended', 'closed')),
    CONSTRAINT chk_trade_org_commission CHECK (commission_bps_override IS NULL OR commission_bps_override <= 10000),
    CONSTRAINT chk_trade_org_rating CHECK (rating_avg >= 0 AND rating_avg <= 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. trade_organization_members
--    role: owner | admin | sales | procurement | finance | approver | viewer
--    Government capabilities are stored in `capabilities` JSON:
--      {"committee_member": true, "auditor": false}
-- -----------------------------------------------------------------------------
CREATE TABLE trade_organization_members (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    user_id         BIGINT UNSIGNED NOT NULL,
    role            VARCHAR(20) NOT NULL DEFAULT 'viewer',
    title           VARCHAR(120) NULL,
    capabilities    JSON NULL,
    status          VARCHAR(16) NOT NULL DEFAULT 'invited', -- invited | active | suspended | removed
    invited_by      BIGINT UNSIGNED NULL,
    invited_at      DATETIME NULL,
    joined_at       DATETIME NULL,
    created_at      DATETIME NULL,
    updated_at      DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_members_org_user (organization_id, user_id),
    KEY idx_trade_members_user (user_id, status),
    KEY idx_trade_members_role (organization_id, role),
    CONSTRAINT fk_trade_members_org FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_members_invited_by FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_members_role CHECK (role IN ('owner', 'admin', 'sales', 'procurement', 'finance', 'approver', 'viewer')),
    CONSTRAINT chk_trade_members_status CHECK (status IN ('invited', 'active', 'suspended', 'removed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. trade_verifications
--    level:  identity | business | export_ready | government
--    status: pending | approved | rejected | expired
-- -----------------------------------------------------------------------------
CREATE TABLE trade_verifications (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    level           VARCHAR(20) NOT NULL DEFAULT 'business',
    status          VARCHAR(16) NOT NULL DEFAULT 'pending',
    documents       JSON NULL,
    submitted_by    BIGINT UNSIGNED NULL,
    submitted_at    DATETIME NULL,
    reviewed_by     BIGINT UNSIGNED NULL,
    reviewed_at     DATETIME NULL,
    review_note     VARCHAR(500) NULL,
    expires_at      DATETIME NULL,
    created_at      DATETIME NULL,
    updated_at      DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_trade_verifications_org (organization_id, status),
    KEY idx_trade_verifications_queue (status, created_at),
    CONSTRAINT fk_trade_verifications_org FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_verifications_submitted_by FOREIGN KEY (submitted_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_verifications_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_verifications_level CHECK (level IN ('identity', 'business', 'export_ready', 'government')),
    CONSTRAINT chk_trade_verifications_status CHECK (status IN ('pending', 'approved', 'rejected', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. trade_supplier_profiles
--    One storefront profile per supplier organization.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_supplier_profiles (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    business_type      VARCHAR(24) NOT NULL DEFAULT 'manufacturer', -- manufacturer | trading_company | agent | cooperative | government_supplier
    year_established   SMALLINT UNSIGNED NULL,
    factory_area_sqm   INT UNSIGNED NULL,
    employee_count     INT UNSIGNED NULL,
    production_lines   SMALLINT UNSIGNED NULL,
    main_markets       JSON NULL,
    certifications     JSON NULL,
    port_of_loading    VARCHAR(120) NULL,
    incoterms          JSON NULL,
    payment_terms      JSON NULL,
    lead_time_days     SMALLINT UNSIGNED NULL,
    sample_available   TINYINT(1) NOT NULL DEFAULT 0,
    oem_odm            JSON NULL,
    capabilities       TEXT NULL,
    created_at         DATETIME NULL,
    updated_at         DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_supplier_profiles_org (organization_id),
    KEY idx_trade_supplier_type (business_type),
    CONSTRAINT fk_trade_supplier_profiles_org FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE CASCADE,
    CONSTRAINT chk_trade_supplier_type CHECK (business_type IN ('manufacturer', 'trading_company', 'agent', 'cooperative', 'government_supplier'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. trade_products
--    channel: b2c | b2b | both
--    status:  draft | active | paused | archived
--    Tier pricing lives in trade_product_tiers; price_min/price_max are
--    denormalized for sorting and search only.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_products (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id  BIGINT UNSIGNED NOT NULL,
    shop_product_id  BIGINT UNSIGNED NULL,
    title            VARCHAR(180) NOT NULL,
    slug             VARCHAR(200) NOT NULL,
    category         VARCHAR(40) NOT NULL DEFAULT 'other',
    description      TEXT NULL,
    unit             VARCHAR(30) NULL,
    moq              BIGINT UNSIGNED NULL,
    currency         CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    price_min        BIGINT UNSIGNED NULL,
    price_max        BIGINT UNSIGNED NULL,
    lead_time_days   SMALLINT UNSIGNED NULL,
    incoterms        JSON NULL,
    hs_code          VARCHAR(20) NULL,
    origin_country   CHAR(2) NULL,
    port_of_loading  VARCHAR(120) NULL,
    packaging        VARCHAR(255) NULL,
    attributes       JSON NULL,
    images           JSON NULL,
    certifications   JSON NULL,
    sample_available TINYINT(1) NOT NULL DEFAULT 0,
    sample_price     BIGINT UNSIGNED NULL,
    channel          VARCHAR(8) NOT NULL DEFAULT 'both',
    status           VARCHAR(16) NOT NULL DEFAULT 'draft',
    is_featured      TINYINT(1) NOT NULL DEFAULT 0,
    views_count      INT UNSIGNED NOT NULL DEFAULT 0,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME NULL,
    updated_at       DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_products_slug (slug),
    KEY idx_trade_products_org_status (organization_id, status),
    KEY idx_trade_products_category (category, status),
    KEY idx_trade_products_price (status, price_min),
    KEY idx_trade_products_featured (status, is_featured),
    KEY idx_trade_products_shop_product (shop_product_id),
    CONSTRAINT fk_trade_products_org FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_products_shop_product FOREIGN KEY (shop_product_id) REFERENCES products (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_products_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_products_channel CHECK (channel IN ('b2c', 'b2b', 'both')),
    CONSTRAINT chk_trade_products_status CHECK (status IN ('draft', 'active', 'paused', 'archived')),
    CONSTRAINT chk_trade_products_price CHECK (price_min IS NULL OR price_max IS NULL OR price_max >= price_min)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. trade_product_tiers
--    max_qty NULL = open-ended top tier. At least one tier must exist before
--    a product can go active (enforced by CatalogService).
-- -----------------------------------------------------------------------------
CREATE TABLE trade_product_tiers (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id        BIGINT UNSIGNED NOT NULL,
    min_qty           BIGINT UNSIGNED NOT NULL,
    max_qty           BIGINT UNSIGNED NULL,
    unit_price        BIGINT UNSIGNED NOT NULL,
    currency          CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at        DATETIME NULL,
    updated_at        DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_product_tiers_min (product_id, min_qty),
    KEY idx_trade_product_tiers_price (product_id, unit_price),
    CONSTRAINT fk_trade_product_tiers_product FOREIGN KEY (product_id) REFERENCES trade_products (id) ON DELETE CASCADE,
    CONSTRAINT chk_trade_product_tiers_range CHECK (max_qty IS NULL OR max_qty >= min_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. trade_contracts
--    Signed agreement that can govern one or many orders.
--    type:   sales | framework | g2g | tender_award
--    status: draft | pending_signature | active | amended | completed | terminated
--    `source_type`/`source_id` is an application-level pointer (quote, order,
--    tender, agreement) and intentionally has no FK so contracts survive any
--    source lifecycle.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_contracts (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    number             VARCHAR(40) NOT NULL,
    type               VARCHAR(20) NOT NULL DEFAULT 'sales',
    status             VARCHAR(20) NOT NULL DEFAULT 'draft',
    buyer_org_id       BIGINT UNSIGNED NULL,
    seller_org_id      BIGINT UNSIGNED NULL,
    source_type        VARCHAR(20) NULL,
    source_id          BIGINT UNSIGNED NULL,
    currency           CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    value              BIGINT UNSIGNED NOT NULL DEFAULT 0,
    starts_at          DATETIME NULL,
    ends_at            DATETIME NULL,
    terms              LONGTEXT NULL,
    buyer_signer_name  VARCHAR(160) NULL,
    buyer_signed_at    DATETIME NULL,
    buyer_signed_by    BIGINT UNSIGNED NULL,
    seller_signer_name VARCHAR(160) NULL,
    seller_signed_at   DATETIME NULL,
    seller_signed_by   BIGINT UNSIGNED NULL,
    signature_hash     CHAR(64) NULL,
    file_path          VARCHAR(500) NULL,
    created_by         BIGINT UNSIGNED NULL,
    created_at         DATETIME NULL,
    updated_at         DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_contracts_number (number),
    KEY idx_trade_contracts_buyer (buyer_org_id, status),
    KEY idx_trade_contracts_seller (seller_org_id, status),
    KEY idx_trade_contracts_source (source_type, source_id),
    CONSTRAINT fk_trade_contracts_buyer FOREIGN KEY (buyer_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_contracts_seller FOREIGN KEY (seller_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_contracts_buyer_signed_by FOREIGN KEY (buyer_signed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_contracts_seller_signed_by FOREIGN KEY (seller_signed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_contracts_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_contracts_type CHECK (type IN ('sales', 'framework', 'g2g', 'tender_award')),
    CONSTRAINT chk_trade_contracts_status CHECK (status IN ('draft', 'pending_signature', 'active', 'amended', 'completed', 'terminated'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 8. trade_rfqs
--    visibility: public | invited
--    status:     draft | open | quoting | awarded | closed | expired | cancelled
--    awarded_quote_id FK is added at the end, after trade_quotes exists.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_rfqs (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    buyer_org_id            BIGINT UNSIGNED NULL,
    buyer_user_id           BIGINT UNSIGNED NOT NULL,
    title                   VARCHAR(180) NOT NULL,
    description             TEXT NULL,
    category                VARCHAR(40) NOT NULL DEFAULT 'other',
    currency                CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    destination_country     CHAR(2) NULL,
    destination_city        VARCHAR(120) NULL,
    incoterm                VARCHAR(8) NULL,
    required_certifications JSON NULL,
    sample_required         TINYINT(1) NOT NULL DEFAULT 0,
    required_lead_days      SMALLINT UNSIGNED NULL,
    visibility              VARCHAR(12) NOT NULL DEFAULT 'public',
    deadline_at             DATETIME NULL,
    status                  VARCHAR(16) NOT NULL DEFAULT 'draft',
    awarded_quote_id        BIGINT UNSIGNED NULL,
    conversation_id         BIGINT UNSIGNED NULL,
    closed_at               DATETIME NULL,
    closed_by               BIGINT UNSIGNED NULL,
    close_reason            VARCHAR(255) NULL,
    created_at              DATETIME NULL,
    updated_at              DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_trade_rfqs_buyer (buyer_org_id, status),
    KEY idx_trade_rfqs_board (visibility, status, deadline_at),
    KEY idx_trade_rfqs_category (category, status),
    KEY idx_trade_rfqs_conversation (conversation_id),
    CONSTRAINT fk_trade_rfqs_buyer_org FOREIGN KEY (buyer_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_rfqs_buyer_user FOREIGN KEY (buyer_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_rfqs_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_rfqs_closed_by FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_rfqs_visibility CHECK (visibility IN ('public', 'invited')),
    CONSTRAINT chk_trade_rfqs_status CHECK (status IN ('draft', 'open', 'quoting', 'awarded', 'closed', 'expired', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 9. trade_rfq_items
-- -----------------------------------------------------------------------------
CREATE TABLE trade_rfq_items (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rfq_id            BIGINT UNSIGNED NOT NULL,
    line_no           SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    name              VARCHAR(180) NOT NULL,
    description       TEXT NULL,
    quantity          BIGINT UNSIGNED NOT NULL,
    unit              VARCHAR(30) NULL,
    target_unit_price BIGINT UNSIGNED NULL,
    specs             JSON NULL,
    created_at        DATETIME NULL,
    updated_at        DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_rfq_items_line (rfq_id, line_no),
    CONSTRAINT fk_trade_rfq_items_rfq FOREIGN KEY (rfq_id) REFERENCES trade_rfqs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 10. trade_rfq_invites
--     status: invited | viewed | quoted | declined
-- -----------------------------------------------------------------------------
CREATE TABLE trade_rfq_invites (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rfq_id          BIGINT UNSIGNED NOT NULL,
    supplier_org_id BIGINT UNSIGNED NOT NULL,
    invited_by      BIGINT UNSIGNED NULL,
    status          VARCHAR(16) NOT NULL DEFAULT 'invited',
    responded_at    DATETIME NULL,
    created_at      DATETIME NULL,
    updated_at      DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_rfq_invites_org (rfq_id, supplier_org_id),
    KEY idx_trade_rfq_invites_supplier (supplier_org_id, status),
    CONSTRAINT fk_trade_rfq_invites_rfq FOREIGN KEY (rfq_id) REFERENCES trade_rfqs (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_rfq_invites_org FOREIGN KEY (supplier_org_id) REFERENCES trade_organizations (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_rfq_invites_invited_by FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_rfq_invites_status CHECK (status IN ('invited', 'viewed', 'quoted', 'declined'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 11. trade_quotes
--     status: draft | sent | revised | accepted | rejected | withdrawn | expired
--     `accepted_rfq_id` is a stored generated column: the database guarantees
--     an RFQ can never have two accepted quotes, even under a race.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_quotes (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rfq_id            BIGINT UNSIGNED NOT NULL,
    supplier_org_id   BIGINT UNSIGNED NOT NULL,
    created_by        BIGINT UNSIGNED NOT NULL,
    currency          CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    incoterm          VARCHAR(8) NULL,
    subtotal          BIGINT UNSIGNED NOT NULL DEFAULT 0,
    shipping_cost     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    total_amount      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    lead_time_days    SMALLINT UNSIGNED NULL,
    valid_until       DATETIME NULL,
    payment_terms     VARCHAR(255) NULL,
    sample_available  TINYINT(1) NOT NULL DEFAULT 0,
    notes             TEXT NULL,
    status            VARCHAR(16) NOT NULL DEFAULT 'draft',
    supersedes_quote_id BIGINT UNSIGNED NULL,
    conversation_id   BIGINT UNSIGNED NULL,
    sent_at           DATETIME NULL,
    accepted_at       DATETIME NULL,
    accepted_by       BIGINT UNSIGNED NULL,
    rejected_at       DATETIME NULL,
    rejection_reason  VARCHAR(255) NULL,
    withdrawn_at      DATETIME NULL,
    accepted_rfq_id   BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status = 'accepted' THEN rfq_id END
    ) STORED,
    created_at        DATETIME NULL,
    updated_at        DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_quotes_accepted_rfq (accepted_rfq_id),
    KEY idx_trade_quotes_rfq (rfq_id, status),
    KEY idx_trade_quotes_supplier (supplier_org_id, status),
    KEY idx_trade_quotes_validity (status, valid_until),
    KEY idx_trade_quotes_conversation (conversation_id),
    CONSTRAINT fk_trade_quotes_rfq FOREIGN KEY (rfq_id) REFERENCES trade_rfqs (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_quotes_supplier FOREIGN KEY (supplier_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_quotes_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_quotes_supersedes FOREIGN KEY (supersedes_quote_id) REFERENCES trade_quotes (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_quotes_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_quotes_accepted_by FOREIGN KEY (accepted_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_quotes_status CHECK (status IN ('draft', 'sent', 'revised', 'accepted', 'rejected', 'withdrawn', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 12. trade_quote_items
-- -----------------------------------------------------------------------------
CREATE TABLE trade_quote_items (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    quote_id    BIGINT UNSIGNED NOT NULL,
    rfq_item_id BIGINT UNSIGNED NULL,
    line_no     SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    name        VARCHAR(180) NOT NULL,
    description TEXT NULL,
    quantity    BIGINT UNSIGNED NOT NULL,
    unit        VARCHAR(30) NULL,
    unit_price  BIGINT UNSIGNED NOT NULL,
    line_total  BIGINT UNSIGNED NOT NULL,
    specs       JSON NULL,
    created_at  DATETIME NULL,
    updated_at  DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_quote_items_line (quote_id, line_no),
    KEY idx_trade_quote_items_rfq_item (rfq_item_id),
    CONSTRAINT fk_trade_quote_items_quote FOREIGN KEY (quote_id) REFERENCES trade_quotes (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_quote_items_rfq_item FOREIGN KEY (rfq_item_id) REFERENCES trade_rfq_items (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 13. trade_tenders (G2B)
--     method: open | limited | direct
--     status: draft | published | closed | evaluating | awarded | cancelled | failed
--     evaluation_method: lowest_price | weighted_score
--     awarded_bid_id FK is added after trade_tender_bids exists.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_tenders (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    number                VARCHAR(40) NOT NULL,
    agency_org_id         BIGINT UNSIGNED NOT NULL,
    created_by            BIGINT UNSIGNED NOT NULL,
    title                 VARCHAR(200) NOT NULL,
    description           LONGTEXT NULL,
    method                VARCHAR(12) NOT NULL DEFAULT 'open',
    category              VARCHAR(40) NOT NULL DEFAULT 'other',
    budget                BIGINT UNSIGNED NOT NULL DEFAULT 0,
    currency              CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    submission_deadline_at DATETIME NOT NULL,
    opening_at            DATETIME NOT NULL,
    evaluation_deadline_at DATETIME NULL,
    evaluation_method     VARCHAR(20) NOT NULL DEFAULT 'weighted_score',
    evaluation_criteria   JSON NULL,
    eligibility           JSON NULL,
    requires_bid_bond     TINYINT(1) NOT NULL DEFAULT 0,
    bid_bond_amount       BIGINT UNSIGNED NULL,
    status                VARCHAR(16) NOT NULL DEFAULT 'draft',
    awarded_bid_id        BIGINT UNSIGNED NULL,
    awarded_at            DATETIME NULL,
    awarded_by            BIGINT UNSIGNED NULL,
    published_at          DATETIME NULL,
    published_by          BIGINT UNSIGNED NULL,
    closed_at             DATETIME NULL,
    cancelled_at          DATETIME NULL,
    cancel_reason         VARCHAR(500) NULL,
    created_at            DATETIME NULL,
    updated_at            DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_tenders_number (number),
    KEY idx_trade_tenders_agency (agency_org_id, status),
    KEY idx_trade_tenders_deadline (status, submission_deadline_at),
    KEY idx_trade_tenders_category (category, status),
    CONSTRAINT fk_trade_tenders_agency FOREIGN KEY (agency_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_tenders_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_tenders_published_by FOREIGN KEY (published_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_tenders_awarded_by FOREIGN KEY (awarded_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_tenders_method CHECK (method IN ('open', 'limited', 'direct')),
    CONSTRAINT chk_trade_tenders_status CHECK (status IN ('draft', 'published', 'closed', 'evaluating', 'awarded', 'cancelled', 'failed')),
    CONSTRAINT chk_trade_tenders_evaluation CHECK (evaluation_method IN ('lowest_price', 'weighted_score')),
    CONSTRAINT chk_trade_tenders_dates CHECK (opening_at >= submission_deadline_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 14. trade_tender_lots
-- -----------------------------------------------------------------------------
CREATE TABLE trade_tender_lots (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tender_id    BIGINT UNSIGNED NOT NULL,
    lot_no       SMALLINT UNSIGNED NOT NULL,
    title        VARCHAR(180) NOT NULL,
    description  TEXT NULL,
    quantity     BIGINT UNSIGNED NOT NULL,
    unit         VARCHAR(30) NULL,
    budget       BIGINT UNSIGNED NULL,
    specs        JSON NULL,
    delivery_at  DATETIME NULL,
    created_at   DATETIME NULL,
    updated_at   DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_tender_lots_no (tender_id, lot_no),
    CONSTRAINT fk_trade_tender_lots_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 15. trade_tender_bids (sealed until tender.opened_at is stamped)
--     status: draft | submitted | withdrawn | disqualified | shortlisted | won | lost
--     bid_bond_status: none | required | submitted | verified | refunded | forfeited
-- -----------------------------------------------------------------------------
CREATE TABLE trade_tender_bids (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tender_id         BIGINT UNSIGNED NOT NULL,
    supplier_org_id   BIGINT UNSIGNED NOT NULL,
    submitted_by      BIGINT UNSIGNED NOT NULL,
    status            VARCHAR(16) NOT NULL DEFAULT 'draft',
    currency          CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    total_amount      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    lead_time_days    SMALLINT UNSIGNED NULL,
    validity_days     SMALLINT UNSIGNED NULL,
    bid_bond_status   VARCHAR(16) NOT NULL DEFAULT 'none',
    technical_score   DECIMAL(5,2) NULL,
    financial_score   DECIMAL(5,2) NULL,
    total_score       DECIMAL(5,2) NULL,
    submitted_at      DATETIME NULL,
    opened_at         DATETIME NULL,
    withdrawn_at      DATETIME NULL,
    withdraw_reason   VARCHAR(255) NULL,
    notes             TEXT NULL,
    created_at        DATETIME NULL,
    updated_at        DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_tender_bids_supplier (tender_id, supplier_org_id),
    KEY idx_trade_tender_bids_status (tender_id, status),
    KEY idx_trade_tender_bids_supplier (supplier_org_id, status),
    CONSTRAINT fk_trade_tender_bids_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_tender_bids_supplier FOREIGN KEY (supplier_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_tender_bids_submitted_by FOREIGN KEY (submitted_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT chk_trade_tender_bids_status CHECK (status IN ('draft', 'submitted', 'withdrawn', 'disqualified', 'shortlisted', 'won', 'lost')),
    CONSTRAINT chk_trade_tender_bids_bond CHECK (bid_bond_status IN ('none', 'required', 'submitted', 'verified', 'refunded', 'forfeited'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 16. trade_tender_bid_items
-- -----------------------------------------------------------------------------
CREATE TABLE trade_tender_bid_items (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bid_id         BIGINT UNSIGNED NOT NULL,
    lot_id         BIGINT UNSIGNED NOT NULL,
    quantity       BIGINT UNSIGNED NOT NULL,
    unit_price     BIGINT UNSIGNED NOT NULL,
    line_total     BIGINT UNSIGNED NOT NULL,
    lead_time_days SMALLINT UNSIGNED NULL,
    specs          JSON NULL,
    created_at     DATETIME NULL,
    updated_at     DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_tender_bid_items_lot (bid_id, lot_id),
    CONSTRAINT fk_trade_tender_bid_items_bid FOREIGN KEY (bid_id) REFERENCES trade_tender_bids (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_tender_bid_items_lot FOREIGN KEY (lot_id) REFERENCES trade_tender_lots (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 17. trade_tender_evaluations
--     One row per committee member per bid. Financial score is computed by the
--     system; technical score is entered by the member.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_tender_evaluations (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tender_id          BIGINT UNSIGNED NOT NULL,
    bid_id             BIGINT UNSIGNED NOT NULL,
    committee_user_id  BIGINT UNSIGNED NOT NULL,
    technical_score    DECIMAL(5,2) NOT NULL DEFAULT 0,
    financial_score    DECIMAL(5,2) NULL,
    comments           TEXT NULL,
    conflict_declared  TINYINT(1) NOT NULL DEFAULT 0,
    submitted_at       DATETIME NULL,
    created_at         DATETIME NULL,
    updated_at         DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_tender_evaluations_member (bid_id, committee_user_id),
    KEY idx_trade_tender_evaluations_tender (tender_id),
    CONSTRAINT fk_trade_tender_evaluations_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_tender_evaluations_bid FOREIGN KEY (bid_id) REFERENCES trade_tender_bids (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_tender_evaluations_member FOREIGN KEY (committee_user_id) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 18. trade_tender_clarifications
-- -----------------------------------------------------------------------------
CREATE TABLE trade_tender_clarifications (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tender_id       BIGINT UNSIGNED NOT NULL,
    asked_by_user_id BIGINT UNSIGNED NULL,
    asked_by_org_id BIGINT UNSIGNED NULL,
    question        TEXT NOT NULL,
    answer          TEXT NULL,
    answered_by     BIGINT UNSIGNED NULL,
    answered_at     DATETIME NULL,
    is_public       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NULL,
    updated_at      DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_trade_tender_clarifications_tender (tender_id, created_at),
    CONSTRAINT fk_trade_tender_clarifications_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_tender_clarifications_asked_user FOREIGN KEY (asked_by_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_tender_clarifications_asked_org FOREIGN KEY (asked_by_org_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_tender_clarifications_answered_by FOREIGN KEY (answered_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 19. trade_g2g_agreements
--     Ceiling-based framework agreement between two government organizations.
--     status: draft | active | suspended | expired | terminated
-- -----------------------------------------------------------------------------
CREATE TABLE trade_g2g_agreements (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    number                 VARCHAR(40) NOT NULL,
    buyer_agency_org_id    BIGINT UNSIGNED NOT NULL,
    seller_agency_org_id   BIGINT UNSIGNED NOT NULL,
    title                  VARCHAR(200) NOT NULL,
    description            LONGTEXT NULL,
    currency               CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ceiling_amount         BIGINT UNSIGNED NOT NULL,
    consumed_amount        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    starts_at              DATETIME NULL,
    ends_at                DATETIME NULL,
    status                 VARCHAR(16) NOT NULL DEFAULT 'draft',
    version                SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    supersedes_agreement_id BIGINT UNSIGNED NULL,
    contract_id            BIGINT UNSIGNED NULL,
    created_by             BIGINT UNSIGNED NOT NULL,
    approved_by            BIGINT UNSIGNED NULL,
    approved_at            DATETIME NULL,
    created_at             DATETIME NULL,
    updated_at             DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_g2g_number (number),
    KEY idx_trade_g2g_buyer (buyer_agency_org_id, status),
    KEY idx_trade_g2g_seller (seller_agency_org_id, status),
    CONSTRAINT fk_trade_g2g_buyer FOREIGN KEY (buyer_agency_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_g2g_seller FOREIGN KEY (seller_agency_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_g2g_supersedes FOREIGN KEY (supersedes_agreement_id) REFERENCES trade_g2g_agreements (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_g2g_contract FOREIGN KEY (contract_id) REFERENCES trade_contracts (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_g2g_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_g2g_approved_by FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_g2g_parties CHECK (buyer_agency_org_id <> seller_agency_org_id),
    CONSTRAINT chk_trade_g2g_status CHECK (status IN ('draft', 'active', 'suspended', 'expired', 'terminated')),
    CONSTRAINT chk_trade_g2g_ceiling CHECK (consumed_amount <= ceiling_amount)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 20. trade_orders
--     mode: b2c | b2b | g2b | g2g
--     source_type: product | listing | quote | tender | agreement | manual
--     status: pending_approval | pending_payment | funded | processing |
--             ready_to_ship | shipped | delivered | accepted | completed |
--             disputed | cancelled | refunded
--     payment_status: unpaid | deposit_paid | funded | released | refunded | paid_external
--     escrow_status:  none | funded | partially_released | released | frozen | refunded
-- -----------------------------------------------------------------------------
CREATE TABLE trade_orders (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    number                VARCHAR(40) NOT NULL,
    mode                  VARCHAR(8) NOT NULL DEFAULT 'b2b',
    buyer_org_id          BIGINT UNSIGNED NULL,
    seller_org_id         BIGINT UNSIGNED NULL,
    buyer_user_id         BIGINT UNSIGNED NOT NULL,
    seller_user_id        BIGINT UNSIGNED NULL,
    source_type           VARCHAR(16) NOT NULL DEFAULT 'manual',
    source_id             BIGINT UNSIGNED NULL,
    quote_id              BIGINT UNSIGNED NULL,
    tender_id             BIGINT UNSIGNED NULL,
    tender_bid_id         BIGINT UNSIGNED NULL,
    g2g_agreement_id      BIGINT UNSIGNED NULL,
    contract_id           BIGINT UNSIGNED NULL,
    currency              CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    fx_rate               DECIMAL(18,8) NOT NULL DEFAULT 1.00000000,
    settlement_currency   CHAR(3) NOT NULL DEFAULT 'ATT',
    settlement_amount     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    subtotal              BIGINT UNSIGNED NOT NULL DEFAULT 0,
    shipping_fee          BIGINT UNSIGNED NOT NULL DEFAULT 0,
    insurance_fee         BIGINT UNSIGNED NOT NULL DEFAULT 0,
    inspection_fee        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    discount_total        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    total                 BIGINT UNSIGNED NOT NULL DEFAULT 0,
    deposit_amount        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    balance_amount        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    commission_bps        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    commission_amount     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    incoterm              VARCHAR(8) NULL,
    payment_terms         VARCHAR(255) NULL,
    shipping_method       VARCHAR(12) NULL,
    destination_country   CHAR(2) NULL,
    destination_city      VARCHAR(120) NULL,
    destination_address   VARCHAR(500) NULL,
    status                VARCHAR(20) NOT NULL DEFAULT 'pending_approval',
    payment_status        VARCHAR(20) NOT NULL DEFAULT 'unpaid',
    escrow_status         VARCHAR(20) NOT NULL DEFAULT 'none',
    requires_approval     TINYINT(1) NOT NULL DEFAULT 0,
    approved_at           DATETIME NULL,
    approved_by           BIGINT UNSIGNED NULL,
    placed_at             DATETIME NULL,
    funded_at             DATETIME NULL,
    processing_at         DATETIME NULL,
    shipped_at            DATETIME NULL,
    delivered_at          DATETIME NULL,
    accepted_at           DATETIME NULL,
    completed_at          DATETIME NULL,
    cancelled_at          DATETIME NULL,
    cancel_reason         VARCHAR(500) NULL,
    cancelled_by          BIGINT UNSIGNED NULL,
    expected_ship_at      DATETIME NULL,
    notes                 TEXT NULL,
    created_at            DATETIME NULL,
    updated_at            DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_orders_number (number),
    UNIQUE KEY uq_trade_orders_quote (quote_id),
    KEY idx_trade_orders_buyer (buyer_org_id, status, created_at),
    KEY idx_trade_orders_seller (seller_org_id, status, created_at),
    KEY idx_trade_orders_buyer_user (buyer_user_id, status),
    KEY idx_trade_orders_tender (tender_id),
    KEY idx_trade_orders_agreement (g2g_agreement_id),
    KEY idx_trade_orders_contract (contract_id),
    KEY idx_trade_orders_status (status, created_at),
    CONSTRAINT fk_trade_orders_buyer_org FOREIGN KEY (buyer_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_orders_seller_org FOREIGN KEY (seller_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_orders_buyer_user FOREIGN KEY (buyer_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_orders_seller_user FOREIGN KEY (seller_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_orders_quote FOREIGN KEY (quote_id) REFERENCES trade_quotes (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_orders_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_orders_tender_bid FOREIGN KEY (tender_bid_id) REFERENCES trade_tender_bids (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_orders_g2g FOREIGN KEY (g2g_agreement_id) REFERENCES trade_g2g_agreements (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_orders_contract FOREIGN KEY (contract_id) REFERENCES trade_contracts (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_orders_approved_by FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_orders_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_orders_mode CHECK (mode IN ('b2c', 'b2b', 'g2b', 'g2g')),
    CONSTRAINT chk_trade_orders_source CHECK (source_type IN ('product', 'listing', 'quote', 'tender', 'agreement', 'manual')),
    CONSTRAINT chk_trade_orders_status CHECK (status IN ('pending_approval', 'pending_payment', 'funded', 'processing', 'ready_to_ship', 'shipped', 'delivered', 'accepted', 'completed', 'disputed', 'cancelled', 'refunded')),
    CONSTRAINT chk_trade_orders_payment CHECK (payment_status IN ('unpaid', 'deposit_paid', 'funded', 'released', 'refunded', 'paid_external')),
    CONSTRAINT chk_trade_orders_escrow CHECK (escrow_status IN ('none', 'funded', 'partially_released', 'released', 'frozen', 'refunded')),
    CONSTRAINT chk_trade_orders_commission CHECK (commission_bps <= 10000),
    CONSTRAINT chk_trade_orders_totals CHECK (total >= discount_total)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 21. trade_order_items
-- -----------------------------------------------------------------------------
CREATE TABLE trade_order_items (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id       BIGINT UNSIGNED NOT NULL,
    product_id     BIGINT UNSIGNED NULL,
    quote_item_id  BIGINT UNSIGNED NULL,
    line_no        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    name           VARCHAR(180) NOT NULL,
    sku            VARCHAR(80) NULL,
    description    TEXT NULL,
    specs          JSON NULL,
    quantity       BIGINT UNSIGNED NOT NULL,
    unit           VARCHAR(30) NULL,
    unit_price     BIGINT UNSIGNED NOT NULL,
    line_total     BIGINT UNSIGNED NOT NULL,
    hs_code        VARCHAR(20) NULL,
    origin_country CHAR(2) NULL,
    created_at     DATETIME NULL,
    updated_at     DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_order_items_line (order_id, line_no),
    KEY idx_trade_order_items_product (product_id),
    CONSTRAINT fk_trade_order_items_order FOREIGN KEY (order_id) REFERENCES trade_orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_order_items_product FOREIGN KEY (product_id) REFERENCES trade_products (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_order_items_quote_item FOREIGN KEY (quote_item_id) REFERENCES trade_quote_items (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 22. trade_order_milestones
--     key: deposit | sample | production | inspection | shipping | delivery | custom
--     status: pending | due | completed | waived | overdue
-- -----------------------------------------------------------------------------
CREATE TABLE trade_order_milestones (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id     BIGINT UNSIGNED NOT NULL,
    sequence     SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    milestone_key VARCHAR(20) NOT NULL DEFAULT 'custom',
    title        VARCHAR(180) NOT NULL,
    percent_bps  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    amount       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    due_at       DATETIME NULL,
    status       VARCHAR(16) NOT NULL DEFAULT 'pending',
    completed_at DATETIME NULL,
    completed_by BIGINT UNSIGNED NULL,
    evidence     JSON NULL,
    created_at   DATETIME NULL,
    updated_at   DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_order_milestones_seq (order_id, sequence),
    KEY idx_trade_order_milestones_due (status, due_at),
    CONSTRAINT fk_trade_order_milestones_order FOREIGN KEY (order_id) REFERENCES trade_orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_order_milestones_completed_by FOREIGN KEY (completed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_order_milestones_key CHECK (milestone_key IN ('deposit', 'sample', 'production', 'inspection', 'shipping', 'delivery', 'custom')),
    CONSTRAINT chk_trade_order_milestones_status CHECK (status IN ('pending', 'due', 'completed', 'waived', 'overdue')),
    CONSTRAINT chk_trade_order_milestones_percent CHECK (percent_bps <= 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 23. trade_escrow_holds
--     One hold per order. Aggregate amounts in order currency; settlement in ATT.
--     status mirrors order escrow status:
--       pending | funded | partially_released | released | refunded | frozen
-- -----------------------------------------------------------------------------
CREATE TABLE trade_escrow_holds (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id           BIGINT UNSIGNED NOT NULL,
    currency           CHAR(3) NOT NULL DEFAULT 'ATT',
    currency_exponent  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    amount             BIGINT UNSIGNED NOT NULL DEFAULT 0,
    released_amount    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    refunded_amount    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    settlement_currency CHAR(3) NOT NULL DEFAULT 'ATT',
    settlement_amount  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    commission_bps     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    commission_amount  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    status             VARCHAR(20) NOT NULL DEFAULT 'pending',
    funding_payment_id BIGINT UNSIGNED NULL,
    funded_at          DATETIME NULL,
    auto_release_at    DATETIME NULL,
    frozen_at          DATETIME NULL,
    freeze_reason      VARCHAR(500) NULL,
    closed_at          DATETIME NULL,
    created_at         DATETIME NULL,
    updated_at         DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_escrow_holds_order (order_id),
    KEY idx_trade_escrow_holds_status (status, auto_release_at),
    KEY idx_trade_escrow_holds_payment (funding_payment_id),
    CONSTRAINT fk_trade_escrow_holds_order FOREIGN KEY (order_id) REFERENCES trade_orders (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_escrow_holds_payment FOREIGN KEY (funding_payment_id) REFERENCES payments (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_escrow_holds_status CHECK (status IN ('pending', 'funded', 'partially_released', 'released', 'refunded', 'frozen')),
    CONSTRAINT chk_trade_escrow_holds_totals CHECK (
        released_amount + refunded_amount <= amount
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 24. trade_escrow_entries
--     Append-only escrow movements.
--     type: fund | release | refund | commission | adjustment
-- -----------------------------------------------------------------------------
CREATE TABLE trade_escrow_entries (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    hold_id               BIGINT UNSIGNED NOT NULL,
    type                  VARCHAR(16) NOT NULL,
    amount                BIGINT UNSIGNED NOT NULL DEFAULT 0,
    settlement_amount     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    milestone_id          BIGINT UNSIGNED NULL,
    wallet_transaction_id BIGINT UNSIGNED NULL,
    payment_id            BIGINT UNSIGNED NULL,
    actor_user_id         BIGINT UNSIGNED NULL,
    note                  VARCHAR(255) NULL,
    metadata              JSON NULL,
    created_at            DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_trade_escrow_entries_hold (hold_id, created_at),
    KEY idx_trade_escrow_entries_wallet (wallet_transaction_id),
    CONSTRAINT fk_trade_escrow_entries_hold FOREIGN KEY (hold_id) REFERENCES trade_escrow_holds (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_escrow_entries_milestone FOREIGN KEY (milestone_id) REFERENCES trade_order_milestones (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_escrow_entries_wallet FOREIGN KEY (wallet_transaction_id) REFERENCES wallet_transactions (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_escrow_entries_payment FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_escrow_entries_actor FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_escrow_entries_type CHECK (type IN ('fund', 'release', 'refund', 'commission', 'adjustment'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 25. trade_shipments
--     mode: sea | air | land | rail | courier
--     status: booked | in_transit | arrived | customs | delivered | exception
-- -----------------------------------------------------------------------------
CREATE TABLE trade_shipments (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id           BIGINT UNSIGNED NOT NULL,
    carrier            VARCHAR(120) NULL,
    mode               VARCHAR(12) NOT NULL DEFAULT 'land',
    tracking_number    VARCHAR(120) NULL,
    booking_no         VARCHAR(120) NULL,
    container_no       VARCHAR(120) NULL,
    port_of_loading    VARCHAR(120) NULL,
    port_of_discharge  VARCHAR(120) NULL,
    etd                DATETIME NULL,
    eta                DATETIME NULL,
    actual_departure_at DATETIME NULL,
    actual_arrival_at  DATETIME NULL,
    status             VARCHAR(16) NOT NULL DEFAULT 'booked',
    exception_note     VARCHAR(500) NULL,
    created_by         BIGINT UNSIGNED NULL,
    created_at         DATETIME NULL,
    updated_at         DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_trade_shipments_order (order_id, status),
    KEY idx_trade_shipments_tracking (tracking_number),
    CONSTRAINT fk_trade_shipments_order FOREIGN KEY (order_id) REFERENCES trade_orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_shipments_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_shipments_mode CHECK (mode IN ('sea', 'air', 'land', 'rail', 'courier')),
    CONSTRAINT chk_trade_shipments_status CHECK (status IN ('booked', 'in_transit', 'arrived', 'customs', 'delivered', 'exception'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 26. trade_documents
--     Private, hash-verified documents attached to an order, contract, tender
--     or dispute. At least one parent id is required by the application layer.
--     visibility: parties | buyer | seller | committee | admin
--     status:     pending | approved | rejected | expired
-- -----------------------------------------------------------------------------
CREATE TABLE trade_documents (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id        BIGINT UNSIGNED NULL,
    contract_id     BIGINT UNSIGNED NULL,
    tender_id       BIGINT UNSIGNED NULL,
    dispute_id      BIGINT UNSIGNED NULL,
    organization_id BIGINT UNSIGNED NULL,
    uploaded_by     BIGINT UNSIGNED NULL,
    type            VARCHAR(32) NOT NULL DEFAULT 'other',
    title           VARCHAR(180) NOT NULL,
    disk            VARCHAR(40) NOT NULL DEFAULT 'private',
    file_path       VARCHAR(500) NOT NULL,
    mime            VARCHAR(120) NULL,
    size_bytes      BIGINT UNSIGNED NULL,
    checksum_sha256 CHAR(64) NULL,
    visibility      VARCHAR(12) NOT NULL DEFAULT 'parties',
    status          VARCHAR(16) NOT NULL DEFAULT 'pending',
    reviewed_by     BIGINT UNSIGNED NULL,
    reviewed_at     DATETIME NULL,
    expires_at      DATETIME NULL,
    created_at      DATETIME NULL,
    updated_at      DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_trade_documents_order (order_id, type),
    KEY idx_trade_documents_contract (contract_id),
    KEY idx_trade_documents_tender (tender_id),
    KEY idx_trade_documents_dispute (dispute_id),
    KEY idx_trade_documents_org (organization_id),
    CONSTRAINT fk_trade_documents_order FOREIGN KEY (order_id) REFERENCES trade_orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_documents_contract FOREIGN KEY (contract_id) REFERENCES trade_contracts (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_documents_tender FOREIGN KEY (tender_id) REFERENCES trade_tenders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_documents_org FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_documents_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_documents_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_documents_visibility CHECK (visibility IN ('parties', 'buyer', 'seller', 'committee', 'admin')),
    CONSTRAINT chk_trade_documents_status CHECK (status IN ('pending', 'approved', 'rejected', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 27. trade_disputes
--     reason_code: quality | quantity | late_delivery | damage | not_as_described | payment | other
--     status: open | under_review | awaiting_seller | awaiting_buyer |
--             resolved_refund | resolved_release | resolved_split | closed | cancelled
--     The generated unique column guarantees at most one open dispute per order.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_disputes (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id          BIGINT UNSIGNED NOT NULL,
    opened_by_user_id BIGINT UNSIGNED NOT NULL,
    opened_by_org_id  BIGINT UNSIGNED NULL,
    against_org_id    BIGINT UNSIGNED NULL,
    reason_code       VARCHAR(24) NOT NULL DEFAULT 'other',
    description       LONGTEXT NULL,
    claimed_amount    BIGINT UNSIGNED NULL,
    status            VARCHAR(24) NOT NULL DEFAULT 'open',
    resolution        VARCHAR(24) NULL,          -- refund | release | split
    resolution_note   TEXT NULL,
    resolved_by       BIGINT UNSIGNED NULL,
    resolved_at       DATETIME NULL,
    escrow_frozen_at  DATETIME NULL,
    sla_due_at        DATETIME NULL,
    open_order_id     BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status IN ('open', 'under_review', 'awaiting_seller', 'awaiting_buyer')
             THEN order_id END
    ) STORED,
    created_at        DATETIME NULL,
    updated_at        DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_disputes_open_order (open_order_id),
    KEY idx_trade_disputes_order (order_id, created_at),
    KEY idx_trade_disputes_queue (status, sla_due_at),
    KEY idx_trade_disputes_org (against_org_id, status),
    CONSTRAINT fk_trade_disputes_order FOREIGN KEY (order_id) REFERENCES trade_orders (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_disputes_opened_user FOREIGN KEY (opened_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_disputes_opened_org FOREIGN KEY (opened_by_org_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_disputes_against_org FOREIGN KEY (against_org_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_disputes_resolved_by FOREIGN KEY (resolved_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_disputes_reason CHECK (reason_code IN ('quality', 'quantity', 'late_delivery', 'damage', 'not_as_described', 'payment', 'other')),
    CONSTRAINT chk_trade_disputes_status CHECK (status IN ('open', 'under_review', 'awaiting_seller', 'awaiting_buyer', 'resolved_refund', 'resolved_release', 'resolved_split', 'closed', 'cancelled')),
    CONSTRAINT chk_trade_disputes_resolution CHECK (resolution IS NULL OR resolution IN ('refund', 'release', 'split'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 28. trade_dispute_evidence
-- -----------------------------------------------------------------------------
CREATE TABLE trade_dispute_evidence (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    dispute_id   BIGINT UNSIGNED NOT NULL,
    uploaded_by  BIGINT UNSIGNED NOT NULL,
    type         VARCHAR(12) NOT NULL DEFAULT 'text', -- text | photo | document
    body         TEXT NULL,
    file_path    VARCHAR(500) NULL,
    created_at   DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_trade_dispute_evidence_dispute (dispute_id, created_at),
    CONSTRAINT fk_trade_dispute_evidence_dispute FOREIGN KEY (dispute_id) REFERENCES trade_disputes (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_dispute_evidence_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT chk_trade_dispute_evidence_type CHECK (type IN ('text', 'photo', 'document'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 29. trade_reviews
--     One review per order per reviewer. Aggregate columns live on
--     trade_organizations (rating_avg / rating_count).
-- -----------------------------------------------------------------------------
CREATE TABLE trade_reviews (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id            BIGINT UNSIGNED NOT NULL,
    reviewer_user_id    BIGINT UNSIGNED NOT NULL,
    reviewer_org_id     BIGINT UNSIGNED NULL,
    reviewee_org_id     BIGINT UNSIGNED NOT NULL,
    rating              TINYINT UNSIGNED NOT NULL,
    quality_rating      TINYINT UNSIGNED NULL,
    communication_rating TINYINT UNSIGNED NULL,
    shipping_rating     TINYINT UNSIGNED NULL,
    service_rating      TINYINT UNSIGNED NULL,
    body                TEXT NULL,
    reply_body          TEXT NULL,
    replied_by          BIGINT UNSIGNED NULL,
    replied_at          DATETIME NULL,
    is_hidden           TINYINT(1) NOT NULL DEFAULT 0,
    hidden_reason       VARCHAR(255) NULL,
    hidden_by           BIGINT UNSIGNED NULL,
    created_at          DATETIME NULL,
    updated_at          DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_reviews_order_reviewer (order_id, reviewer_user_id),
    KEY idx_trade_reviews_reviewee (reviewee_org_id, is_hidden, created_at),
    CONSTRAINT fk_trade_reviews_order FOREIGN KEY (order_id) REFERENCES trade_orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_reviews_reviewer_user FOREIGN KEY (reviewer_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_reviews_reviewer_org FOREIGN KEY (reviewer_org_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_reviews_reviewee_org FOREIGN KEY (reviewee_org_id) REFERENCES trade_organizations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_trade_reviews_replied_by FOREIGN KEY (replied_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_reviews_hidden_by FOREIGN KEY (hidden_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_trade_reviews_rating CHECK (rating BETWEEN 1 AND 5),
    CONSTRAINT chk_trade_reviews_quality CHECK (quality_rating IS NULL OR quality_rating BETWEEN 1 AND 5),
    CONSTRAINT chk_trade_reviews_communication CHECK (communication_rating IS NULL OR communication_rating BETWEEN 1 AND 5),
    CONSTRAINT chk_trade_reviews_shipping CHECK (shipping_rating IS NULL OR shipping_rating BETWEEN 1 AND 5),
    CONSTRAINT chk_trade_reviews_service CHECK (service_rating IS NULL OR service_rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 30. trade_audit_events
--     Append-only, hash-chained audit log. `hash = sha256(previous_hash|payload)`.
--     Government actions are mandatory; financial actions are also recorded.
--     No updated_at column by design.
-- -----------------------------------------------------------------------------
CREATE TABLE trade_audit_events (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject_type    VARCHAR(40) NOT NULL,
    subject_id      BIGINT UNSIGNED NOT NULL,
    organization_id BIGINT UNSIGNED NULL,
    actor_user_id   BIGINT UNSIGNED NULL,
    actor_role      VARCHAR(20) NULL,
    action          VARCHAR(60) NOT NULL,
    from_status     VARCHAR(24) NULL,
    to_status       VARCHAR(24) NULL,
    reason          VARCHAR(500) NULL,
    metadata        JSON NULL,
    ip_address      VARCHAR(45) NULL,
    user_agent      VARCHAR(255) NULL,
    previous_hash   CHAR(64) NULL,
    hash            CHAR(64) NOT NULL,
    created_at      DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trade_audit_hash (hash),
    KEY idx_trade_audit_subject (subject_type, subject_id, id),
    KEY idx_trade_audit_org (organization_id, created_at),
    KEY idx_trade_audit_action (action, created_at),
    CONSTRAINT fk_trade_audit_org FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    CONSTRAINT fk_trade_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 31. Forward foreign keys that could not exist at table-creation time
-- -----------------------------------------------------------------------------

ALTER TABLE trade_rfqs
    ADD CONSTRAINT fk_trade_rfqs_awarded_quote
        FOREIGN KEY (awarded_quote_id) REFERENCES trade_quotes (id) ON DELETE SET NULL;

ALTER TABLE trade_tenders
    ADD CONSTRAINT fk_trade_tenders_awarded_bid
        FOREIGN KEY (awarded_bid_id) REFERENCES trade_tender_bids (id) ON DELETE SET NULL;

-- trade_documents is declared before trade_disputes; attach its dispute FK now.
ALTER TABLE trade_documents
    ADD CONSTRAINT fk_trade_documents_dispute
        FOREIGN KEY (dispute_id) REFERENCES trade_disputes (id) ON DELETE CASCADE;

-- -----------------------------------------------------------------------------
-- 32. Extend the existing spot board (backward compatible)
--     Existing listings/inquiries keep working; new columns are nullable or
--     defaulted. Trade type values `g2b` / `g2g` become valid for notices.
-- -----------------------------------------------------------------------------

ALTER TABLE trade_listings
    ADD COLUMN organization_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD COLUMN trade_product_id BIGINT UNSIGNED NULL AFTER organization_id,
    ADD COLUMN allow_rfq TINYINT(1) NOT NULL DEFAULT 1 AFTER contact_email,
    ADD COLUMN visibility VARCHAR(16) NOT NULL DEFAULT 'public' AFTER allow_rfq,
    ADD COLUMN terms TEXT NULL AFTER visibility,
    ADD KEY idx_trade_listings_org (organization_id),
    ADD KEY idx_trade_listings_product (trade_product_id),
    ADD CONSTRAINT fk_trade_listings_org
        FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_trade_listings_product
        FOREIGN KEY (trade_product_id) REFERENCES trade_products (id) ON DELETE SET NULL,
    ADD CONSTRAINT chk_trade_listings_visibility
        CHECK (visibility IN ('public', 'org_only'));

ALTER TABLE trade_inquiries
    ADD COLUMN organization_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD COLUMN rfq_id BIGINT UNSIGNED NULL AFTER organization_id,
    ADD COLUMN quote_id BIGINT UNSIGNED NULL AFTER rfq_id,
    ADD KEY idx_trade_inquiries_org (organization_id),
    ADD KEY idx_trade_inquiries_rfq (rfq_id),
    ADD CONSTRAINT fk_trade_inquiries_org
        FOREIGN KEY (organization_id) REFERENCES trade_organizations (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_trade_inquiries_rfq
        FOREIGN KEY (rfq_id) REFERENCES trade_rfqs (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_trade_inquiries_quote
        FOREIGN KEY (quote_id) REFERENCES trade_quotes (id) ON DELETE SET NULL;

-- -----------------------------------------------------------------------------
-- 33. Seed rows required before enabling escrow in production
--     (created lazily by WalletService::system() at runtime, listed here for ops)
-- -----------------------------------------------------------------------------
-- wallets: type=system, code='trade_clearing', name='Trade escrow clearing',
--          balance=0, currency='ATT'
--
-- New WalletTransaction reasons (application constants, no DDL):
--   trade_escrow_fund, trade_escrow_release, trade_escrow_refund,
--   trade_commission, trade_fee, trade_fee_refund
--
-- New messages.type values (VARCHAR(16), no DDL):
--   trade_quote, trade_order, trade_bid, trade_contract
-- =============================================================================
-- End of Atutu Trade v2 schema
-- =============================================================================
