-- =============================================================================
-- Atutu DocScan (the Scanner mini app) — production schema (MySQL 8.0+ / MariaDB 10.4+)
-- =============================================================================
-- Target database : `atutu`
--
-- This file mirrors database/migrations/2027_05_23_000001_create_docscan_tables.php
-- one column at a time so the schema can be read, diffed and reviewed without
-- running PHP. The migration is the executable artefact; this is its mirror.
--
-- Design notes
--   * Member-owned tables on the default connection, not suite tables. A person
--     scanning their own utility bill is not acting for a workspace, and
--     `SuiteContext` would hide the row from them the moment they were outside a
--     tenant.
--   * The `docscan_pages` original/processed split is the whole design. The
--     original bytes are what the camera saw and are never overwritten, so a crop
--     or a filter is a reversible decision rather than a loss. The processed bytes
--     are what a PDF, a share link and a print job are built from.
--   * Geometry lives on the page, not in the pixels: `crop` is a quad in the
--     ORIGINAL image's pixel space, so rotating or re-filtering a page never
--     compounds resampling error the way baking each edit into the image would.
--   * Every byte lives on the disk named by `ATUTU_DOCSCAN_DISK` under
--     `docscan/{user_id}/{document_id}/{kind}-{position}.{ext}`; these rows keep the
--     paths, never the images.
--   * `docscan_pages.signature_id` is a bare id column: `foreignId()` without
--     `constrained()`. A signature may be deleted while pages still point at it, so
--     `DocScanService::render()` treats a missing row as "no plate" instead of
--     failing the page, and `DocScanService::deleteSignature()` nulls the column
--     explicitly on the way out.
--   * Money: none. The scanner charges nothing at any door.
--   * Apply order: after the users tables. No other module's migration is needed.
--   * Down-migration drops all eight tables in dependency order (see the
--     migration's `down()`); member paper is unrecoverable afterwards, so a backup
--     of the disk and of these rows comes first.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. docscan_folders
--    Nested shelves. Removing a folder is a label change, never a paper delete:
--    `parent_id` and `folder_id` are `nullOnDelete`, so the scans go unfiled.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_folders` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `name`        VARCHAR(80)     NOT NULL,
  `color`       VARCHAR(9)      NULL,
  `parent_id`   BIGINT UNSIGNED NULL,
  `sort_order`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
  `created_at`  TIMESTAMP       NULL,
  `updated_at`  TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  KEY `docscan_folders_user_active_index` (`user_id`, `is_active`, `sort_order`),
  CONSTRAINT `docscan_folders_user_id_foreign`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_folders_parent_id_foreign`
    FOREIGN KEY (`parent_id`) REFERENCES `docscan_folders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. docscan_documents
--    One piece of paper (or one stack). `number` is the human handle a member can
--    quote to support: DSN-YYMMDD-XXXXXX, generated in `DocScanService::number()`.
--
--    status      draft | ready | archived   (DocScanDocument::STATUSES)
--    doc_type    one of the fifteen kinds in DocScanDocument::TYPES; free-form
--                values are folded to `other`, so a new kind is data, not code
--    source      scan | camera | import | received
--    ocr_status  none | done | partial | failed   — a separate axis from status:
--                a page can be a good scan whose text was never extracted
--
--    The lock lives here, and it is a per-member window rather than a row flag:
--    `passcode_attempts` / `passcode_locked_until` cool a guessing run down, while
--    "this member typed the code four minutes ago" is cache state
--    (`docscan-un:{document}:{user}`) so an unattended phone loses the ability to
--    read the deed again by itself.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_documents` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `number`               VARCHAR(32)     NOT NULL,
  `user_id`              BIGINT UNSIGNED NOT NULL,
  `folder_id`            BIGINT UNSIGNED NULL,
  `title`                VARCHAR(180)    NOT NULL,
  `doc_type`             VARCHAR(32)     NOT NULL DEFAULT 'other',
  `status`               VARCHAR(16)     NOT NULL DEFAULT 'ready',
  `source`               VARCHAR(16)     NOT NULL DEFAULT 'scan',
  `page_count`           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `thumb_path`           VARCHAR(320)    NULL,
  `tags`                 JSON            NULL,
  `is_favorite`          TINYINT(1)      NOT NULL DEFAULT 0,
  `is_locked`            TINYINT(1)      NOT NULL DEFAULT 0,
  `passcode_hash`        VARCHAR(100)    NULL,
  `passcode_set_at`      TIMESTAMP       NULL,
  `passcode_attempts`    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `passcode_locked_until` TIMESTAMP      NULL,
  `ocr_status`           VARCHAR(16)     NOT NULL DEFAULT 'none',
  `ocr_lang`             VARCHAR(16)     NOT NULL DEFAULT 'my+en',
  `ocr_chars`            INT UNSIGNED    NOT NULL DEFAULT 0,
  `ocr_at`               TIMESTAMP       NULL,
  `view_count`           INT UNSIGNED    NOT NULL DEFAULT 0,
  `download_count`       INT UNSIGNED    NOT NULL DEFAULT 0,
  `size_bytes`           BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at`           TIMESTAMP       NULL,
  `metadata`             JSON            NULL,
  `created_at`           TIMESTAMP       NULL,
  `updated_at`           TIMESTAMP       NULL,
  `deleted_at`           TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `docscan_documents_number_unique` (`number`),
  KEY `docscan_documents_user_status_updated_index` (`user_id`, `status`, `updated_at`),
  KEY `docscan_documents_user_favorite_index` (`user_id`, `is_favorite`),
  KEY `docscan_documents_user_type_index` (`user_id`, `doc_type`),
  KEY `docscan_documents_user_folder_index` (`user_id`, `folder_id`),
  KEY `docscan_documents_user_ocr_index` (`user_id`, `ocr_status`),
  CONSTRAINT `docscan_documents_user_id_foreign`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_documents_folder_id_foreign`
    FOREIGN KEY (`folder_id`) REFERENCES `docscan_folders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. docscan_pages
--    One side of one sheet. `position` is 1-based and unique inside the document,
--    which is what `DocScanService::reorder()` rewrites when a page moves.
--
--    filter      none | magic | color | black_white | grayscale | lighten |
--                darken | blueprint | doc_mode   (DocScanPage::FILTERS)
--    rotation    0 | 90 | 180 | 270
--
--    JSON columns, with the shape each writer actually stores:
--      crop        {"quad": [[x,y],[x,y],[x,y],[x,y]]}  — integers in the
--                  ORIGINAL image's pixel space, authored before rotation
--      enhance     free-form tuning carried into ScanEnhancer::process()
--      watermark   {"text": <=60 chars, "tile": path|null, "opacity": 0.05..1.0,
--                   "spacing": 120..900, "angle": -90..90}
--                  `tile` is only ever written by DocScanService::storeTile() from an
--                  uploaded PNG — a path named inside the JSON map is ignored, because that
--                  would be a link around the passcode. Blank `text` with no tile clears the
--                  mark; a free member always gets the deterrent 'ATUTU' tile at render time
--                  regardless of what their row says
--      annotations list of marks, each {"kind": ink|highlight|box|text|stamp|
--                  signature, "points"|"x","y": fractions in 0..1, ...}; the one
--                  `signature` mark also carries {"rect": {x,y,w}}, which is where the
--                  stamped plate sits — placement is an annotation, not a column
--      ocr_blocks  the boxes the vision model reported, normalised to the page
--
--    `ocr_confidence` is SMALLINT UNSIGNED (0..100) although OcrService computes a
--    float; the store rounds it. `NULL` means "never measured", which is different
--    from a measured 0.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_pages` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id`      BIGINT UNSIGNED NOT NULL,
  `position`         SMALLINT UNSIGNED NOT NULL,
  `signature_id`     BIGINT UNSIGNED NULL,          -- deliberately no FK
  `original_path`    VARCHAR(320)    NOT NULL,
  `original_mime`    VARCHAR(40)     NOT NULL DEFAULT 'image/jpeg',
  `original_bytes`   INT UNSIGNED    NOT NULL DEFAULT 0,
  `original_width`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `original_height`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `processed_path`   VARCHAR(320)    NULL,
  `processed_mime`   VARCHAR(40)     NOT NULL DEFAULT 'image/jpeg',
  `processed_bytes`  INT UNSIGNED    NOT NULL DEFAULT 0,
  `width`            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `height`           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `rotation`         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `filter`           VARCHAR(20)     NOT NULL DEFAULT 'magic',
  `crop`             JSON            NULL,
  `enhance`          JSON            NULL,
  `watermark`        JSON            NULL,
  `annotations`      JSON            NULL,
  `ocr_text`         MEDIUMTEXT      NULL,
  `ocr_blocks`       JSON            NULL,
  `ocr_confidence`   SMALLINT UNSIGNED NULL,
  `ocr_at`           TIMESTAMP       NULL,
  `created_at`       TIMESTAMP       NULL,
  `updated_at`       TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `docscan_pages_document_position_unique` (`document_id`, `position`),
  KEY `docscan_pages_document_ocr_index` (`document_id`, `ocr_at`),
  CONSTRAINT `docscan_pages_document_id_foreign`
    FOREIGN KEY (`document_id`) REFERENCES `docscan_documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. docscan_signatures
--    The plate, drawn once and stamped on many documents.
--    created_from  pad | image | typed   (DocScanSignature::SOURCES); an unknown
--                  value falls back to `pad` rather than being rejected, because
--                  the field is a label on the member's own work, not a permission.
--    `user_id = 0` never happens; signatures are stored with the document id slot
--    set to 0 in the path (`docscan/{user}/0/signature-xxxxxxxx.png`).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_signatures` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `name`         VARCHAR(80)     NOT NULL,
  `path`         VARCHAR(320)    NOT NULL,
  `mime`         VARCHAR(40)     NOT NULL DEFAULT 'image/png',
  `bytes`        INT UNSIGNED    NOT NULL DEFAULT 0,
  `width`        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `height`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `ink_color`    VARCHAR(9)      NOT NULL DEFAULT '#10161F',
  `created_from` VARCHAR(16)     NOT NULL DEFAULT 'pad',
  `is_default`   TINYINT(1)      NOT NULL DEFAULT 0,
  `created_at`   TIMESTAMP       NULL,
  `updated_at`   TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  KEY `docscan_signatures_user_default_index` (`user_id`, `is_default`),
  CONSTRAINT `docscan_signatures_user_id_foreign`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. docscan_shares
--    The anonymous door. `token` is hex from `share.token_bytes` random bytes (18 by
--    default, clamped to 8..20 so the 40-character column always holds it: 36 chars
--    for the default), and the route matches it as [0-9A-F]{16,40}. It is the whole
--    credential, so it is never derived from anything guessable about the document.
--
--    mode             view | download
--    A link never inherits the document's passcode; it carries its own
--    `password_hash` instead, and a wrong password burns one of `max_uses` so a
--    brute force against a public URL dies on the use cap rather than running
--    forever. `uses` counts reads; `last_seen_at` is what the owner reads as
--    "did anybody actually open it".
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_shares` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id`     BIGINT UNSIGNED NOT NULL,
  `created_by`      BIGINT UNSIGNED NOT NULL,
  `token`           VARCHAR(40)     NOT NULL,
  `mode`            VARCHAR(12)     NOT NULL DEFAULT 'view',
  `password_hash`   VARCHAR(100)    NULL,
  `allow_download`  TINYINT(1)      NOT NULL DEFAULT 1,
  `allow_comment`   TINYINT(1)      NOT NULL DEFAULT 0,
  `expires_at`      TIMESTAMP       NULL,
  `max_uses`        SMALLINT UNSIGNED NULL,
  `uses`            INT UNSIGNED    NOT NULL DEFAULT 0,
  `last_seen_at`    TIMESTAMP       NULL,
  `revoked_at`      TIMESTAMP       NULL,
  `note`            VARCHAR(200)    NULL,
  `created_at`      TIMESTAMP       NULL,
  `updated_at`      TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `docscan_shares_token_unique` (`token`),
  KEY `docscan_shares_document_revoked_index` (`document_id`, `revoked_at`),
  KEY `docscan_shares_expires_index` (`expires_at`),
  CONSTRAINT `docscan_shares_document_id_foreign`
    FOREIGN KEY (`document_id`) REFERENCES `docscan_documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_shares_created_by_foreign`
    FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. docscan_reviews
--    A named colleague with a seat on the paper, which is the difference between a
--    link and collaboration: an invitee is discoverable by `GET /docscan/reviews/mine`.
--
--    role   view | comment | edit   (DocScanReview::ROLES)
--    state  invited | accepted | declined
--
--    Unanswered is not invisible: `state = invited` grants nothing, so an
--    unaccepted seat is a 404 on the document doors rather than a 403 — confirming
--    that a document id exists is itself a disclosure about a stranger's paperwork.
--    The unique pair is the seat: one role per colleague per document.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_reviews` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id`  BIGINT UNSIGNED NOT NULL,
  `reviewer_id`  BIGINT UNSIGNED NOT NULL,
  `invited_by`   BIGINT UNSIGNED NOT NULL,
  `role`         VARCHAR(12)     NOT NULL DEFAULT 'comment',
  `state`        VARCHAR(12)     NOT NULL DEFAULT 'invited',
  `responded_at` TIMESTAMP       NULL,
  `created_at`   TIMESTAMP       NULL,
  `updated_at`   TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `docscan_reviews_document_reviewer_unique` (`document_id`, `reviewer_id`),
  KEY `docscan_reviews_reviewer_state_index` (`reviewer_id`, `state`),
  CONSTRAINT `docscan_reviews_document_id_foreign`
    FOREIGN KEY (`document_id`) REFERENCES `docscan_documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_reviews_reviewer_id_foreign`
    FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_reviews_invited_by_foreign`
    FOREIGN KEY (`invited_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. docscan_comments
--    Notes on the paper, optionally pinned to a spot. `anchor` carries the point in
--    that page's normalised 0..1 space, so a note survives a re-crop or a resize.
--    Deleting a page takes its anchors with it (`cascadeOnDelete`); the document row
--    stays so the thread is not shredded.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_comments` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id`  BIGINT UNSIGNED NOT NULL,
  `page_id`      BIGINT UNSIGNED NULL,
  `author_id`    BIGINT UNSIGNED NOT NULL,
  `body`         TEXT            NOT NULL,
  `anchor`       JSON            NULL,
  `created_at`   TIMESTAMP       NULL,
  `updated_at`   TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  KEY `docscan_comments_document_created_index` (`document_id`, `created_at`),
  KEY `docscan_comments_author_created_index` (`author_id`, `created_at`),
  CONSTRAINT `docscan_comments_document_id_foreign`
    FOREIGN KEY (`document_id`) REFERENCES `docscan_documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_comments_page_id_foreign`
    FOREIGN KEY (`page_id`) REFERENCES `docscan_pages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_comments_author_id_foreign`
    FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 8. docscan_exports
--    A built file that remembers it was built, rather than a streamed response: the
--    member can come back to "the PDF I sent on the 4th", and the row is what the
--    sweeper (`DocScanExportService::prune()`, run by `php artisan
--    docscan:prune-exports`, scheduled hourlyAt(41) in routes/console.php) walks.
--
--    kind    pdf | jpeg | txt | zip   (DocScanExport::KINDS)
--    status  pending | ready | failed
--            A superseded export is marked failed with
--            'Superseded by a newer export.' and its bytes removed; nothing is
--            silently overwritten.
--    `path` starts life as the literal string 'pending' and only becomes a real
--    disk path once the bytes exist, so a crashed build leaves a row that is
--    obviously not downloadable rather than a row pointing at nothing.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `docscan_exports` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id`  BIGINT UNSIGNED NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `kind`         VARCHAR(12)     NOT NULL,
  `disk`         VARCHAR(32)     NOT NULL DEFAULT 'local',
  `path`         VARCHAR(320)    NOT NULL,
  `mime`         VARCHAR(60)     NOT NULL DEFAULT 'application/pdf',
  `filename`     VARCHAR(180)    NULL,
  `bytes`        INT UNSIGNED    NOT NULL DEFAULT 0,
  `status`       VARCHAR(12)     NOT NULL DEFAULT 'ready',
  `options`      JSON            NULL,
  `error`        VARCHAR(240)    NULL,
  `expires_at`   TIMESTAMP       NULL,
  `created_at`   TIMESTAMP       NULL,
  `updated_at`   TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  KEY `docscan_exports_user_kind_created_index` (`user_id`, `kind`, `created_at`),
  KEY `docscan_exports_document_kind_index` (`document_id`, `kind`),
  CONSTRAINT `docscan_exports_document_id_foreign`
    FOREIGN KEY (`document_id`) REFERENCES `docscan_documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `docscan_exports_user_id_foreign`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Reading the shape back
-- =============================================================================
-- Which tables a scanner answer comes from:
--
--   "how many pages?"            docscan_documents.page_count (denormalised by
--                                DocScanService::syncCounts(), rebuilt on every
--                                add/reorder/remove)
--   "how much disk?"             docscan_documents.size_bytes, and for a real
--                                audit SUM(original_bytes + processed_bytes) over
--                                docscan_pages — the untouched photo is the bigger
--                                half, which is what DocScanService::usage() counts
--   "search my papers"           title / number on docscan_documents LIKE, plus
--                                ocr_text on docscan_pages (see FindScans)
--   "is it readable right now?"  passcode_hash + the cache window, never a column
--   "who can see it?"            docscan_shares (anonymous) UNION docscan_reviews
--                                (named, accepted only)
--
-- No table in this file is shared with another module, and no row here is money.
