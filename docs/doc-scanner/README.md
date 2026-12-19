# Atutu DocScan — the Scanner mini app

**Status:** implemented. Backend `app/Modules/DocScan` (HTTP + services + platform capabilities + `docscan:prune-exports`), tile manifest `doc-scanner` (launcher position 51, delivery `native`), proven by `tests/Feature/DocScanModuleTest.php` (20), `tests/Feature/DocScanHttpTest.php` (16) and `tests/Feature/DocScanManifestTest.php` (6) on the server, and by `Mobile/test/docscan/docscan_contract_test.dart` (22) on the handset — that last one drives the real `Dio` → `ApiClient` → `DocScanRepository` stack, so it fails if a door's payload stops matching the envelope rules in §1.1 of [02-api-state-machine.md](02-api-state-machine.md). `docs/openapi.yaml` is the live API contract.

What the member gets is CamScanner's job description on Atutu's own rails: photograph paper, get a clean page, sign it, annotate it, read the words out of it, lock it, hand it to a colleague — and every one of those steps reachable from another mini app through the capability broker instead of a private endpoint.

| File | What it covers |
|---|---|
| [00-architecture.md](00-architecture.md) | storage model, the original/processed split, the GD pipeline, OCR through the AI gateway, quota tiers, platform wiring |
| [01-schema.sql](01-schema.sql) | MySQL DDL for the eight `docscan_*` tables, mirroring `database/migrations/2027_05_23_000001_create_docscan_tables.php` |
| [02-api-state-machine.md](02-api-state-machine.md) | endpoint catalogue, envelopes, lock and share state machines, error codes, capability contracts |
| [03-mobile-ux.md](03-mobile-ux.md) | the six doors on the tile, capture/edit/sign/export flows, offline rules |

---

## Scope, stated plainly

Implemented here:

| CamScanner feature | Where it lives |
|---|---|
| Scan → sharp image / PDF | `DocScanService::addPage()` (GD warp + filters) → `DocScanExportService` (`pdf`, `jpeg`, `txt`, `zip`) |
| Smart crop, auto enhance | `crop` quad in original pixel space, `auto_crop` edge detection, filters `none…blueprint` |
| E-signature | `docscan_signatures` + `DocScanSignatureController`, stamped on a page via `signature_id` at `DocScanService::signatureSpot()` — a `signature`-kind annotation rect moves the plate, otherwise it sits low-right |
| Annotation, custom watermark | `annotations` (ink/highlight/…) and `watermark` JSON on the page, drawn at render time. GD has no Myanmar shaping, so the phone draws the words into a PNG tile and uploads it as `watermark_tile`; the server owns the repetition (spacing floor `120`, tilt, fade) and falls back to its own Latin glyphs when only text arrives |
| OCR text extraction | `OcrService` over the existing AI vision gateway, Burmese + English |
| Share by link / email / social | `docscan_shares` tokens, `DocScanLinkController` public doors, OS share sheet on mobile |
| Collaboration, comments | `docscan_reviews` (invite by user id or phone), `docscan_comments` with page anchors |
| Passcode-locked documents | `is_locked` + `passcode_hash`, per-member unlock window, attempt cooldown |
| Password-protected expiring links | `password_hash`, `expires_at`, `max_uses`, guessing lockout |
| Folders / categories | `docscan_folders` (nested) + `doc_type` catalogue mirroring the capture sheet |
| Batch PDF download | `POST /docscan/exports/bundle` (up to `export.batch_max` scans in one ZIP) |
| .txt export of extracted text | `kind = txt` |

Deliberately **not** implemented, because each needs a paid third-party account this deployment does not have:

- **Fax to 30+ countries** — needs Telnyx or eFax credentials. Nothing in the module pretends otherwise; there is no fax route.
- **Box / Google Drive / Dropbox / OneDrive / Evernote sync** — needs per-provider OAuth apps. Atutu's own locker (`cloud-storage`) is the target instead; `ATUTU_CLOUD_METER_DOCSCAN` decides whether scans count against that allowance.
- **AirPrint** — iOS/Android print dialogs are reached through the OS share sheet from the exported file; there is no server-side print job.

---

## Environment

| Key | Default | Effect |
|---|---|---|
| `ATUTU_DOCSCAN_ENABLED` | `true` | `false` answers **503** on every door — both API prefixes and the public link — with `The document scanner is switched off on this server right now.` Stored scans stay untouched |
| `ATUTU_DOCSCAN_DISK` | `local` | any `filesystems.php` disk name; the private disk keeps bytes off the public URL |
| `ATUTU_DOCSCAN_MAX_PAGES` | `20` | page ceiling used when the member's tier sets none (`DocScanQuotas` wins first) |
| `ATUTU_DOCSCAN_MAX_UPLOAD` | `12582912` | bytes accepted per photo |
| `ATUTU_DOCSCAN_MAX_EDGE` | `1600` | longest edge of a stored render |
| `ATUTU_DOCSCAN_BINARISE_EDGE` | `1200` | working resolution for edge detection |
| `ATUTU_DOCSCAN_MAX_ANNOTATIONS` | `60` | marks kept per page |
| `ATUTU_DOCSCAN_JPEG_QUALITY` | `82` | re-encode quality of a page |
| `ATUTU_DOCSCAN_OCR` | `true` | switches extraction off without breaking the rest |
| `ATUTU_DOCSCAN_OCR_LANG` | `my+en` | default language pair |
| `ATUTU_DOCSCAN_OCR_MAX_EDGE` | `1400` | what the vision model is shown |
| `ATUTU_DOCSCAN_OCR_MINUTES` | `10` | how long one extraction may run |
| `ATUTU_DOCSCAN_PREMIUM_RANK` | `1` | membership rank unlocking the premium column; `0` disables the gate |
| `ATUTU_DOCSCAN_FREE_*` | see [00-architecture.md](00-architecture.md#5-quotas) | the free tier's ceilings |
| `ATUTU_DOCSCAN_FREE_DOCUMENTS` | `50` | scans a free member may keep (`0` = no ceiling) |
| `ATUTU_DOCSCAN_FREE_STORAGE_MB` | `200` | total bytes across originals, renders and exports |
| `ATUTU_DOCSCAN_FREE_PAGES` | `20` | pages in one free scan |
| `ATUTU_DOCSCAN_FREE_COLLABORATORS` | `3` | colleagues one scan may be opened to |
| `ATUTU_DOCSCAN_FREE_SHARES` | `2` | live links per scan |
| `ATUTU_DOCSCAN_FREE_OCR_PAGES` | `3` | pages read by the text engine per member per day |
| `ATUTU_DOCSCAN_PREMIUM_STORAGE_MB` | `5120` | premium storage allowance |
| — premium column | fixed | `documents 0` (uncapped), `pages 60`, `collaborators 40`, `shares 10`, `ocr 200/day`, and the three switches a free tier cannot have: `passcode`, `watermark_free`, `batch_export` |
| `ATUTU_DOCSCAN_SHARE_DAYS` / `ATUTU_DOCSCAN_SHARE_MAX_DAYS` | `14` / `180` | share link lifetime defaults |
| `ATUTU_DOCSCAN_LINK_BASE` | `` | an operator's own viewer page; empty means the API door is the link |
| `ATUTU_DOCSCAN_EXPORT_TTL` | `1440` | minutes a built file stays downloadable |
| `ATUTU_DOCSCAN_EXPORT_KEEP_DAYS` | `7` | days the bytes are kept before the sweeper removes them |
| `ATUTU_DOCSCAN_EXPORT_TIMEOUT` | `20` | seconds per page while assembling |
| `ATUTU_DOCSCAN_BATCH_MAX` | `25` | scans one bulk download may gather |
| `ATUTU_DOCSCAN_UNLOCK_MINUTES` | `10` | how long typing the passcode keeps pages readable for that member |
| `ATUTU_CLOUD_METER_DOCSCAN` | `false` | count scanner bytes against the paid cloud locker |

---

## Doors and the sweeper

The vertical is **35 paths and 50 operations**, declared once in `routes/api.php` and mounted twice by
`bootstrap/app.php` — every door answers at `/api/docscan/...` and `/api/v1/docscan/...`, so the count in
`php artisan route:list --path=docscan` (100) is double what the contract in `docs/openapi.yaml` lists (50).
The anonymous half is `docscan/links/{token}`, which carries `EnsureDocScanEnabled` and its own throttle
instead of `auth:sanctum`.

`docscan:prune-exports` is the retention pass: it lifts the bytes of every export that stopped being readable
(`expires_at` passed) plus every row older than `ATUTU_DOCSCAN_EXPORT_KEEP_DAYS`, including the half-built
`pending` rows a crashed render leaves behind. It is scheduled `hourlyAt(41)` in `routes/console.php`, and it
never touches a member's saved copy in `cloud-storage` — `CloudFileService::saveSubject()` copies the file onto
the locker's own disk, so a swept export and a kept export are different bytes.

