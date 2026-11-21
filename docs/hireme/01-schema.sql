-- =============================================================================
-- HireMe v2 — production schema (MySQL 8.0+ / MariaDB 10.4+)
-- =============================================================================
-- Target database : `atutu`
-- Design notes
--   * Money is stored as BIGINT minor units (ATT has no minor unit; 1 = 1 A).
--   * All datetimes are server-side UTC; the API renders Asia/Yangon.
--   * Existing tables are EXTENDED, not duplicated:
--       hireme_requests  -> hire_service_requests
--       chat_messages    -> messages (type = 'hire_offer', reference = offer)
--       chat_offers      -> hire_offers            (new)
--       job_sessions     -> hire_job_sessions      (new)
--       payments         -> payments + hire_invoices (per-settlement invoice)
--       ratings          -> hire_reviews
--   * Run inside a transaction where the engine allows DDL snapshots; take a
--     backup first. Down-migration is intentionally not included because
--     dropping financial columns destroys audit data.
--   * Apply after: 2026_11_18_000001_create_hire_me_tables.php
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. hire_profiles
--    Per-professional commission override and a hard block for commission debt.
-- -----------------------------------------------------------------------------
ALTER TABLE hire_profiles
    ADD COLUMN commission_bps SMALLINT UNSIGNED NULL AFTER hourly_rate,
    ADD COLUMN jobs_blocked_at DATETIME NULL AFTER suspended_at,
    ADD COLUMN jobs_blocked_reason VARCHAR(191) NULL AFTER jobs_blocked_at,
    ADD CONSTRAINT chk_hire_profiles_commission
        CHECK (commission_bps IS NULL OR commission_bps <= 5000);

-- -----------------------------------------------------------------------------
-- 2. chat_offers
--    Created BEFORE the ALTER on hire_service_requests because requests gain an
--    FK to the accepted offer.
--
--    total_amount semantics by job_type:
--      one_off            price
--      recurring_session  price * sessions_count
--      hourly             price * estimated_hours  (estimate; invoice uses actual)
--
--    The generated column + unique index is the database-level guarantee that a
--    request can never have two accepted offers, even under a race.
-- -----------------------------------------------------------------------------
CREATE TABLE hire_offers (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id            BIGINT UNSIGNED NOT NULL,
    conversation_id       BIGINT UNSIGNED NOT NULL,
    message_id            BIGINT UNSIGNED NULL,
    created_by            BIGINT UNSIGNED NOT NULL,
    offered_by            VARCHAR(16) NOT NULL,           -- customer | professional
    professional_id       BIGINT UNSIGNED NULL,
    hire_profile_id       BIGINT UNSIGNED NULL,
    job_type              VARCHAR(24) NOT NULL,           -- one_off | recurring_session | hourly
    currency              CHAR(3) NOT NULL DEFAULT 'ATT',
    price                 BIGINT NOT NULL,
    total_amount          BIGINT NOT NULL,
    sessions_count        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    session_duration_minutes SMALLINT UNSIGNED NULL,
    estimated_hours       DECIMAL(5,2) NULL,
    max_hours             DECIMAL(5,2) NULL,              -- hourly: customer-visible cap
    recurrence            JSON NULL,                      -- see 02-api-state-machine.md
    scheduled_start_at    DATETIME NULL,
    scheduled_end_at      DATETIME NULL,
    settlement_plan       VARCHAR(16) NOT NULL DEFAULT 'per_session',
    milestone_size        SMALLINT UNSIGNED NULL,
    cancellation_hours    SMALLINT UNSIGNED NOT NULL DEFAULT 24,
    terms                 TEXT NULL,
    status                VARCHAR(16) NOT NULL DEFAULT 'pending',
    supersedes_offer_id   BIGINT UNSIGNED NULL,
    expires_at            DATETIME NULL,
    accepted_at           DATETIME NULL,
    accepted_by           BIGINT UNSIGNED NULL,
    rejected_at           DATETIME NULL,
    rejection_reason      VARCHAR(191) NULL,
    withdrawn_at          DATETIME NULL,
    accepted_request_id   BIGINT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN status = 'accepted' THEN request_id END) STORED,
    created_at            DATETIME NULL,
    updated_at            DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_hire_offers_message (message_id),
    UNIQUE KEY uq_hire_offers_one_accepted (accepted_request_id),
    KEY idx_hire_offers_request (request_id, status, id),
    KEY idx_hire_offers_conversation (conversation_id, id),
    KEY idx_hire_offers_professional (professional_id, status),
    KEY idx_hire_offers_expiry (status, expires_at),
    KEY idx_hire_offers_supersedes (supersedes_offer_id),
    CONSTRAINT fk_hire_offers_request
        FOREIGN KEY (request_id) REFERENCES hire_service_requests (id) ON DELETE CASCADE,
    CONSTRAINT fk_hire_offers_conversation
        FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
    CONSTRAINT fk_hire_offers_message
        FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE SET NULL,
    CONSTRAINT fk_hire_offers_creator
        FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_hire_offers_professional
        FOREIGN KEY (professional_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_hire_offers_profile
        FOREIGN KEY (hire_profile_id) REFERENCES hire_profiles (id) ON DELETE SET NULL,
    CONSTRAINT fk_hire_offers_accepted_by
        FOREIGN KEY (accepted_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_hire_offers_supersedes
        FOREIGN KEY (supersedes_offer_id) REFERENCES hire_offers (id) ON DELETE SET NULL,
    CONSTRAINT chk_hire_offers_job_type
        CHECK (job_type IN ('one_off', 'recurring_session', 'hourly')),
    CONSTRAINT chk_hire_offers_status
        CHECK (status IN ('pending', 'accepted', 'rejected', 'withdrawn', 'expired', 'superseded')),
    CONSTRAINT chk_hire_offers_amounts
        CHECK (price > 0 AND total_amount > 0 AND sessions_count >= 1),
    CONSTRAINT chk_hire_offers_milestone
        CHECK (settlement_plan IN ('per_session', 'milestone'))
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. job_sessions
--    Every accepted offer generates N rows. A one-off job is a single row with
--    sequence 1, so completion/payment code has one code path.
-- -----------------------------------------------------------------------------
CREATE TABLE hire_job_sessions (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id            BIGINT UNSIGNED NOT NULL,
    offer_id              BIGINT UNSIGNED NOT NULL,
    professional_id       BIGINT UNSIGNED NOT NULL,
    sequence              SMALLINT UNSIGNED NOT NULL,
    status                VARCHAR(20) NOT NULL DEFAULT 'scheduled',
    scheduled_start_at    DATETIME NOT NULL,
    scheduled_end_at      DATETIME NULL,
    duration_minutes      SMALLINT UNSIGNED NULL,
    started_at            DATETIME NULL,
    work_completed_at     DATETIME NULL,
    approved_at           DATETIME NULL,
    settled_at            DATETIME NULL,
    cancelled_at          DATETIME NULL,
    cancelled_by          BIGINT UNSIGNED NULL,
    cancellation_reason   VARCHAR(191) NULL,
    hours_worked          DECIMAL(5,2) NULL,
    amount                BIGINT NOT NULL DEFAULT 0,
    currency              CHAR(3) NOT NULL DEFAULT 'ATT',
    professional_notes    TEXT NULL,
    evidence              JSON NULL,                      -- [{path, mime, size}]
    rework_count          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    rework_reason         VARCHAR(500) NULL,
    last_rework_at        DATETIME NULL,
    metadata              JSON NULL,
    created_at            DATETIME NULL,
    updated_at            DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_hire_sessions_request_sequence (request_id, sequence),
    KEY idx_hire_sessions_status_start (status, scheduled_start_at),
    KEY idx_hire_sessions_professional (professional_id, status),
    KEY idx_hire_sessions_request_status (request_id, status, sequence),
    KEY idx_hire_sessions_offer (offer_id),
    CONSTRAINT fk_hire_sessions_request
        FOREIGN KEY (request_id) REFERENCES hire_service_requests (id) ON DELETE CASCADE,
    CONSTRAINT fk_hire_sessions_offer
        FOREIGN KEY (offer_id) REFERENCES hire_offers (id) ON DELETE CASCADE,
    CONSTRAINT fk_hire_sessions_professional
        FOREIGN KEY (professional_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_hire_sessions_cancelled_by
        FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_hire_sessions_status
        CHECK (status IN ('scheduled', 'in_progress', 'work_completed', 'rework_requested',
                          'approved', 'payment_pending', 'settled', 'cancelled', 'missed')),
    CONSTRAINT chk_hire_sessions_hours
        CHECK (hours_worked IS NULL OR hours_worked > 0)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. hireme_requests (hire_service_requests)
--    status is widened: 'work_completed' (14), 'payment_pending' (15),
--    'awaiting_payment' (16) and 'rework_requested' (16) do not fit VARCHAR(15).
--    cancelled_by is widened: 'professional' is 12 chars and does not fit 10.
-- -----------------------------------------------------------------------------
ALTER TABLE hire_service_requests
    MODIFY COLUMN status VARCHAR(24) NOT NULL DEFAULT 'open',
    MODIFY COLUMN payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
    MODIFY COLUMN cancelled_by VARCHAR(16) NULL,
    ADD COLUMN job_type VARCHAR(24) NULL AFTER profession,
    ADD COLUMN posting_fee BIGINT NOT NULL DEFAULT 0 AFTER budget_max,
    ADD COLUMN posting_fee_payment_id BIGINT UNSIGNED NULL AFTER posting_fee,
    ADD COLUMN posting_fee_refunded_at DATETIME NULL AFTER posting_fee_payment_id,
    ADD COLUMN payment_timing VARCHAR(12) NOT NULL DEFAULT 'postpaid' AFTER posting_fee_refunded_at,
    ADD COLUMN accepted_offer_id BIGINT UNSIGNED NULL AFTER accepted_bid_id,
    ADD COLUMN conversation_id BIGINT UNSIGNED NULL AFTER accepted_offer_id,
    ADD COLUMN active_session_id BIGINT UNSIGNED NULL AFTER conversation_id,
    ADD COLUMN agreed_at DATETIME NULL AFTER agreed_amount,
    ADD COLUMN locked_at DATETIME NULL AFTER agreed_at,
    ADD COLUMN sessions_total SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER agreed_at,
    ADD COLUMN sessions_settled SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER sessions_total,
    ADD COLUMN rating_due TINYINT(1) NOT NULL DEFAULT 0 AFTER sessions_settled,
    ADD COLUMN expires_at DATETIME NULL AFTER bidding_closes_at,
    ADD COLUMN agreed_terms JSON NULL AFTER cancellation_reason,
    ADD COLUMN last_activity_at DATETIME NULL AFTER agreed_terms,
    ADD UNIQUE KEY uq_hire_requests_accepted_offer (accepted_offer_id),
    ADD KEY idx_hire_requests_expiry (status, expires_at),
    ADD CONSTRAINT fk_hire_requests_posting_fee_payment
        FOREIGN KEY (posting_fee_payment_id) REFERENCES payments (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_hire_requests_accepted_offer
        FOREIGN KEY (accepted_offer_id) REFERENCES hire_offers (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_hire_requests_conversation
        FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_hire_requests_active_session
        FOREIGN KEY (active_session_id) REFERENCES hire_job_sessions (id) ON DELETE SET NULL,
    ADD CONSTRAINT chk_hire_requests_payment_timing
        CHECK (payment_timing IN ('postpaid', 'escrow')),
    ADD CONSTRAINT chk_hire_requests_job_type
        CHECK (job_type IS NULL OR job_type IN ('one_off', 'recurring_session', 'hourly')),
    ADD CONSTRAINT chk_hire_requests_settled
        CHECK (sessions_settled <= sessions_total);

-- -----------------------------------------------------------------------------
-- 5. applications (hire_bids)
--    An application now owns a chat thread so negotiation can start immediately.
-- -----------------------------------------------------------------------------
ALTER TABLE hire_bids
    ADD COLUMN conversation_id BIGINT UNSIGNED NULL AFTER professional_id,
    ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'request_feed' AFTER conversation_id,
    ADD COLUMN withdrawn_at DATETIME NULL AFTER responded_at,
    ADD COLUMN rejected_reason VARCHAR(191) NULL AFTER withdrawn_at,
    ADD KEY idx_hire_bids_conversation (conversation_id),
    ADD CONSTRAINT fk_hire_bids_conversation
        FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE SET NULL;

-- -----------------------------------------------------------------------------
-- 6. invoices (hire_invoices)
--    One invoice per request was wrong for recurring jobs. Invoices are now a
--    numbered sequence per request and cover one session (per_session plan) or
--    a milestone group (milestone plan) through hire_invoice_sessions.
--    `platform_fee` is kept as the commission amount for backward compatibility.
-- -----------------------------------------------------------------------------
ALTER TABLE hire_invoices
    MODIFY COLUMN status VARCHAR(20) NOT NULL DEFAULT 'issued',
    ADD COLUMN sequence SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER service_request_id,
    ADD COLUMN job_type VARCHAR(24) NULL AFTER sequence,
    ADD COLUMN settlement_plan VARCHAR(16) NOT NULL DEFAULT 'per_session' AFTER job_type,
    ADD COLUMN period_start DATETIME NULL AFTER settlement_plan,
    ADD COLUMN period_end DATETIME NULL AFTER period_start,
    ADD COLUMN commission_bps SMALLINT UNSIGNED NOT NULL DEFAULT 1000 AFTER professional_payout,
    ADD COLUMN commission_status VARCHAR(16) NOT NULL DEFAULT 'pending' AFTER commission_bps,
    ADD COLUMN commission_collected_at DATETIME NULL AFTER commission_status,
    ADD COLUMN payment_channel VARCHAR(16) NULL AFTER commission_collected_at,
    ADD COLUMN customer_sent_at DATETIME NULL AFTER payment_channel,
    ADD COLUMN professional_received_at DATETIME NULL AFTER customer_sent_at,
    ADD COLUMN due_at DATETIME NULL AFTER professional_received_at,
    ADD COLUMN disputed_at DATETIME NULL AFTER due_at,
    ADD COLUMN voided_at DATETIME NULL AFTER disputed_at,
    ADD COLUMN void_reason VARCHAR(191) NULL AFTER voided_at,
    ADD UNIQUE KEY uq_hire_invoices_request_sequence (service_request_id, sequence),
    ADD KEY idx_hire_invoices_status_due (status, due_at),
    ADD KEY idx_hire_invoices_professional_status (professional_id, status),
    ADD CONSTRAINT chk_hire_invoices_commission_status
        CHECK (commission_status IN ('pending', 'collected', 'waived', 'failed')),
    ADD CONSTRAINT chk_hire_invoices_channel
        CHECK (payment_channel IS NULL OR payment_channel IN ('cash', 'kpay', 'wave_money', 'wallet')),
    ADD CONSTRAINT chk_hire_invoices_settlement_plan
        CHECK (settlement_plan IN ('per_session', 'milestone'));

-- The FK on service_request_id was supported by the old unique index. The new
-- composite unique key has service_request_id as its leftmost column and can
-- carry the FK, so the drop is a separate statement.
ALTER TABLE hire_invoices
    DROP INDEX hire_invoices_service_request_id_unique;

CREATE TABLE hire_invoice_sessions (
    invoice_id   BIGINT UNSIGNED NOT NULL,
    session_id   BIGINT UNSIGNED NOT NULL,
    amount       BIGINT NOT NULL,
    created_at   DATETIME NULL,
    PRIMARY KEY (invoice_id, session_id),
    UNIQUE KEY uq_hire_invoice_sessions_session (session_id),
    KEY idx_hire_invoice_sessions_invoice (invoice_id),
    CONSTRAINT fk_hire_invoice_sessions_invoice
        FOREIGN KEY (invoice_id) REFERENCES hire_invoices (id) ON DELETE CASCADE,
    CONSTRAINT fk_hire_invoice_sessions_session
        FOREIGN KEY (session_id) REFERENCES hire_job_sessions (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. ratings (hire_reviews)
--    One review per settled invoice (so recurring jobs can be rated per
--    session/milestone). The old "one review per request" unique key is removed.
-- -----------------------------------------------------------------------------
ALTER TABLE hire_reviews
    ADD COLUMN invoice_id BIGINT UNSIGNED NULL AFTER service_request_id,
    ADD COLUMN session_id BIGINT UNSIGNED NULL AFTER invoice_id,
    ADD COLUMN reviewer_role VARCHAR(16) NOT NULL DEFAULT 'customer' AFTER professional_id,
    ADD COLUMN tags JSON NULL AFTER comment,
    ADD COLUMN dimensions JSON NULL AFTER tags,
    ADD COLUMN is_public TINYINT(1) NOT NULL DEFAULT 1 AFTER dimensions,
    ADD COLUMN professional_reply TEXT NULL AFTER is_public,
    ADD COLUMN replied_at DATETIME NULL AFTER professional_reply,
    ADD COLUMN hidden_at DATETIME NULL AFTER replied_at,
    ADD COLUMN hidden_by BIGINT UNSIGNED NULL AFTER hidden_at,
    ADD UNIQUE KEY uq_hire_reviews_invoice (invoice_id),
    ADD KEY idx_hire_reviews_request (service_request_id),
    ADD KEY idx_hire_reviews_professional_rating (professional_id, rating, created_at),
    ADD KEY idx_hire_reviews_tags (professional_id, created_at),
    ADD CONSTRAINT fk_hire_reviews_invoice
        FOREIGN KEY (invoice_id) REFERENCES hire_invoices (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_hire_reviews_session
        FOREIGN KEY (session_id) REFERENCES hire_job_sessions (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_hire_reviews_hidden_by
        FOREIGN KEY (hidden_by) REFERENCES users (id) ON DELETE SET NULL,
    ADD CONSTRAINT chk_hire_reviews_rating
        CHECK (rating BETWEEN 1 AND 5);

-- The old unique index also carried the service_request_id FK; the plain key
-- added above now carries it, so the drop is separate.
ALTER TABLE hire_reviews
    DROP INDEX hire_reviews_service_request_id_unique;

-- -----------------------------------------------------------------------------
-- 8. payments
--    `payments` stays channel-agnostic. A hire payment has subject = invoice.
--    Status stays pending until the professional confirms receipt; the two
--    confirmation timestamps are what the settlement state machine reads.
-- -----------------------------------------------------------------------------
ALTER TABLE payments
    ADD COLUMN reported_at DATETIME NULL AFTER paid_at,
    ADD COLUMN confirmed_at DATETIME NULL AFTER reported_at,
    ADD COLUMN confirmed_by BIGINT UNSIGNED NULL AFTER confirmed_at,
    ADD COLUMN channel_reference VARCHAR(191) NULL AFTER gateway_reference,
    DROP INDEX payments_subject_type_subject_id_index,
    ADD KEY idx_payments_subject_status (subject_type, subject_id, status),
    ADD CONSTRAINT fk_payments_confirmed_by
        FOREIGN KEY (confirmed_by) REFERENCES users (id) ON DELETE SET NULL;

-- -----------------------------------------------------------------------------
-- 9. chat message lookup for offer cards
--    `messages` already has messages_reference_type_reference_id_index, so the
--    offer card is found through the existing morph index. No DDL required.
-- -----------------------------------------------------------------------------

-- -----------------------------------------------------------------------------
-- 10. audit trail
-- -----------------------------------------------------------------------------
ALTER TABLE hire_request_events
    ADD COLUMN session_id BIGINT UNSIGNED NULL AFTER service_request_id,
    ADD COLUMN correlation_id CHAR(26) NULL AFTER actor_id,
    ADD COLUMN ip_address VARCHAR(45) NULL AFTER correlation_id,
    ADD KEY idx_hire_events_session (session_id, id),
    ADD CONSTRAINT fk_hire_events_session
        FOREIGN KEY (session_id) REFERENCES hire_job_sessions (id) ON DELETE SET NULL;

-- -----------------------------------------------------------------------------
-- 11. Backfill (existing escrow-era data)
-- -----------------------------------------------------------------------------
UPDATE hire_service_requests
SET job_type = 'one_off'
WHERE job_type IS NULL;

UPDATE hire_service_requests
SET sessions_total = 1
WHERE sessions_total = 0
  AND status IN ('assigned', 'en_route', 'arrived', 'in_progress', 'completed');

UPDATE hire_service_requests
SET payment_timing = 'escrow'
WHERE payment_status = 'held';

UPDATE hire_invoices
SET sequence = 1
WHERE sequence = 0 OR sequence IS NULL;

-- Existing reviews predate invoices; they are grandfathered with NULL invoice_id.
-- Existing accepted bids keep accepted_offer_id = NULL and are read through the
-- legacy path until they reach a terminal state.
