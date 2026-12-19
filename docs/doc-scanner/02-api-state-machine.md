# DocScan API and state machines

35 paths, 50 operations, mounted twice: `bootstrap/app.php:75-81` loads `routes/api.php` under
`/api` and again under `/api/v1`, so every door below exists at both `/api/docscan/...` and
`/api/v1/docscan/...`. `php artisan route:list --path=docscan` therefore prints 100 entries, and
`docs/openapi.yaml` documents 50 — the spec is the contract, the route list is the double mount.

| Group | Declared | Middleware |
|---|---|---|
| Member library | `routes/api.php:4350` | `EnsureDocScanEnabled`, `auth:sanctum`, `token.ability:mobile`, `RejectBannedUsers`, `TouchLastSeen`, `throttle:user-api` (plus a per-door throttle, named in the catalogue) |
| Anonymous link | `routes/api.php:4331` | `EnsureDocScanEnabled`, `throttle:60,1` — `ResolveOptionalViewer` on the comment door only |

---

## 1. Envelopes

| Shape | Where |
|---|---|
| `{"data": {...}}` | one row: document, page, share, review, comment, signature, folder, export, plan |
| `{"data": [...], "scope", "page", "total", "has_more"}` | `GET /docscan/documents` — a scanner library is infinite, so the list says whether there is more rather than making the client count |
| `{"data": [...]}` | the other lists (`folders`, `signatures`, `shares`, `reviewers`, `comments`, `exports`, `reviews/mine`) |
| `{"deleted": true, "id": n, ...}` | every DELETE, with the counters that changed riding along (e.g. `page_count`) |
| `{"locked": true, "set_at": …}`, `{"locked": false}`, `{"unlocked": true, "minutes": n}` | the passcode doors — no `data` wrapper, because what they report is a state change rather than a row |
| raw bytes + `Content-Type` | the pixel doors: `…/image`, `…/cover`, `…/signatures/{id}/image`, `…/download`, and the link doors |

No door ever returns a filesystem path as a usable URL. `cover_path` and `image_path` in the
resources are **route fragments** (`docscan/documents/{id}/cover`), and they are `null` while the
viewer may not see the page — a client that renders a locked scan's cover would defeat the passcode
through the library list.

Two booleans travel with every document and page, and they are the client's whole affordance model:

- `locked` — this viewer may not see page contents right now. `quad`, `cover_path` and `image_path`
  are nulled when it is true.
- `abilities` — `{write, share, review, comment, destroy}`, computed by
  `DocScanDocument::abilitiesFor()` from ownership plus the reviewer's role. `write` follows the
  `edit` role because the server's write guard does; `share` stays with the owner, because a link
  hands the whole document to strangers and that is not a delegated act.

### 1.1 What a handset can actually see

`app/Modules/Shared/Http/Middleware/ApiEnvelope.php` runs on the `/api/v1` mount only, and it is not
cosmetic: a body that already has a `data` key keeps `data` and **moves every sibling into `meta`**.
`Mobile/lib/core/network/api_client.dart:200-229` (`_normalize`) then hands the `parse` callback
`data` alone when `data` is a Map — the `meta` siblings are dropped — while a List becomes
`{'data': [...], ...meta}`, so a list keeps its pager numbers. The app's base URL is
`…/public/api/v1`, so this is the only path a shipped request takes. (`Mobile/lib/features/vpn/domain/vpn_models.dart:308`
says the same thing for the VPN module; `docScanRow()` in `docscan_models.dart` is this module's
single copy of that tolerance.)

The rule the module follows, and `DocScanHttpTest` asserts:

- **Anything the screen renders lives inside `data`.** `GET /plan` nests `ocr` and
  `pages_left_today` in the row rather than beside it, and `POST /documents/{document}/ocr` does the
  same for `ocr_status` and `ocr` — a quota sheet that cannot read the gateway's state would answer
  "no text model here" on a server that has one.
- **A sibling of `data` is advisory.** `GET /documents/{document}` carries `pages_left_today` and
  `ocr` as `meta`, which the mobile models never read; the same keys reach that screen through
  `/plan`. A future door must not put a required field there.
- Bare-map bodies (`{"locked": true}`, `{"unlocked": true, "minutes": 10}`, `{"deleted": true, …}`)
  have no `data` key, so the whole map becomes `data` and survives intact.

---

## 2. Catalogue

Throttle names in parentheses are the extra limiter on that door; `user-api` is on all of them.

### Library

| Method | Path | Notes |
|---|---|---|
| GET | `/plan` | `DocScanQuotas::plan()` — ceilings, usage, `premium`, `source`, `rank`, plus OCR `availability` and `pages_left_today` **inside** `data` (§1.1) |
| GET | `/documents` | query `page, per_page≤100, scope=mine\|review, q, type, folder (id or `none`), status, favorite`; `q` searches title, number **and `pages.ocr_text`**; `scope=mine` hides `archived` unless asked for |
| POST | `/documents` (`messages`) | `title≤180, doc_type, source, folder_id, tags≤12×40, ocr_lang, keep_days 1..3650` → 201 |
| GET | `/documents/{document}` | full row with pages |
| PATCH | `/documents/{document}` | the same fields plus `status` (`draft/ready/archived`), `is_favorite`; blank title is ignored rather than stored |
| DELETE | `/documents/{document}` | removes every byte the document owns (`forgetDocument`), 403 *Only the owner of this scan can delete it.* |
| GET | `/documents/{document}/cover` | JPEG bytes of page one's thumbnail; 403 while `locked` |

### Pages

| Method | Path | Notes |
|---|---|---|
| POST | `/documents/{document}/pages` (`media`) | multipart `photo` (required image, `max_upload_bytes`), optional `render`, `quad`, `rotation`, `filter`, `enhance`, `auto_crop` → 201. With no quad and `auto_crop` the server runs edge detection; a quad that fails sanity checks falls back to the full frame instead of losing the page |
| POST | `/documents/{document}/pages/order` (`messages`) | `ids` 1..200 → positions rewritten in one pass (the fixture proves no unique-index clash and no lost page) |
| GET | `/documents/{document}/pages/{page}` | one refreshed row |
| PATCH | `/documents/{document}/pages/{page}` (`media`) | `render`, `watermark_tile` (PNG ≤ 2048 kB), `quad`, `rotation`, `filter`, `enhance`, `watermark`, `annotations`, `signature_id` — see §4 |
| DELETE | `/documents/{document}/pages/{page}` | page bytes, its cover and its watermark tile |
| GET | `/documents/{document}/pages/{page}/image` | the processed JPEG, served through the passcode rule; 404 *That page has no image yet.* |

### Text

| Method | Path | Notes |
|---|---|---|
| POST | `/documents/{document}/ocr` (`10,1`) | every page, spending `ocr_pages_per_day`; returns per-page statuses and the rolled-up `ocr_status`, with `ocr` inside the same row (§1.1) |
| POST | `/documents/{document}/pages/{page}/ocr` (`10,1`) | one page |
| GET | `/documents/{document}/text` | document body, per-page text and blocks, `ocr_confidence` |
| PATCH | `/documents/{document}/pages/{page}/text` | the member's correction of a misread; `lang` retags the page |

### Signatures

`GET /signatures` · `POST /signatures` (`media`, PNG bytes with `name` and `is_default`) ·
`PATCH /signatures/{signature}` · `DELETE /signatures/{signature}` (pages keep their pixels, their
`signature_id` is nulled) · `GET /signatures/{signature}/image`.

### Folders

`GET /folders` · `POST /folders` (`messages`) · `PATCH /folders/{folder}` · `DELETE /folders/{folder}`.
Nesting is a `parent_id` chain; deleting a folder reports what happened to the scans inside it rather
than promising a cascade the server may refuse.

### Sharing and collaboration

| Method | Path | Notes |
|---|---|---|
| GET / POST (`20,1`) | `/documents/{document}/shares` | owner only. Create takes `mode` (`view\|download`), `password ≤72` (premium), `days 1..365` clamped to `share.max_days`, `max_uses 0..100000` (0 ⇒ unlimited), `allow_download` (default **on**), `allow_comment` (default **off**), `note ≤200`. A document with a passcode cannot be link-shared at all: 422 *Remove the passcode before sharing this scan by link, or invite a member instead.* Hitting the ceiling is 422 with the count in the sentence |
| DELETE | `/shares/{share}` | sets `revoked_at`; the token stops working for everyone immediately |
| GET / POST (`messages`) | `/documents/{document}/reviewers` | invite by `user_id` **or** `phone`, with `role` in `view\|comment\|edit` |
| GET | `/reviews/mine` | invitations and accepted seats, for the "waiting on you" badge |
| PATCH | `/reviews/{review}` | the invited member alone: `accept` true/false |
| DELETE | `/reviews/{review}` | owner withdraws a seat |
| GET / POST (`messages`) | `/documents/{document}/comments` | anchored to `page_id` when given |
| DELETE | `/comments/{comment}` | author or owner |

### Exports

| Method | Path | Notes |
|---|---|---|
| POST | `/documents/{document}/exports` (`orders`) | `kind` in `pdf\|jpeg\|txt\|zip`, `rotate` → 201 with the row |
| GET | `/documents/{document}/exports` | history, newest first |
| GET | `/exports/{export}/download` | `attachment` with the real filename; 404 *That file is no longer on this server. Build it again.* once unreadable |
| DELETE | `/exports/{export}` | bytes and row |
| POST | `/exports/bundle` (`10,1`) | `ids` (validated against `export.batch_max`) + `label ≤60` → ZIP with `X-Bundled-Documents` and `X-Skipped-Documents`, **no row** (a bundle spans documents and an export row belongs to one). Scans outside the library are dropped and counted rather than answered with a quietly smaller archive; 404 *None of those scans are in your library.* and 422 *Nothing could be assembled. Each scan needs at least one page.* close the other two cases |

### Anonymous link doors

| Method | Path | Notes |
|---|---|---|
| GET | `/links/{token}` | the share plus its pages, or a refusal; token constrained to `[0-9A-F]{16,40}` |
| GET | `/links/{token}/pages/{page}/image` (`media`) | password from `X-Share-Password`, query `password` only as the `<img>` fallback |
| GET | `/links/{token}/download` (`10,1`) | needs `allow_download`; a premium-only kind on a free owner's link is refused |
| POST | `/links/{token}/comments` (`messages`) | needs `allow_comment` **and** a signed-in member (401 *Sign in to Atutu to leave a note on this scan.*) |

---

## 3. State machines

### Document lifecycle

```
POST /documents ──► status=draft ──► pages added ──► status=ready ──► status=archived
                         │                                              │
                         └──────────── DELETE (bytes + rows) ◄───────────┘
```

`status` is the member's shelf; `scope=mine` hides `archived` by default, so an archived scan is out
of the way but not gone. `expires_at` comes from `keep_days` through `DocScanService::expiry()`
(clamped to 3650 days, `null` when the member did not ask for a window — kept until deleted), and
`is_credential` marks the four types Atutu treats as papers a person cannot easily replace —
`id_card`, `certificate`, `tax_roll`, `contract` — so clients can be louder about them.

### OCR roll-up (`DocScanTextService::rollUp`)

| `ocr_status` | Set when |
|---|---|
| `none` | no page attempted, or the document has no pages |
| `done` | every attempted page carries text |
| `partial` | some pages carry text, others do not |
| `failed` | pages were attempted and none produced text |

`pages.ocr_text` is the member-editable truth after a correction; `ocr_confidence` is the rounded
mean of the block confidences, and `null` means never measured — which is a different fact from a
measured `0`.

### The passcode

```
unlocked ──POST /passcode (premium, ≥6 digits)──► locked + passcode_hash
   ▲                                                   │
   │  DELETE /passcode                                 │ GET any page door
   │                                                   ▼
   └──────────────── owner types code ──► unlocked-for-this-member (cache, unlock_minutes)
```

`maySeePages()` = `document->revealsPages(viewer)` **or** (owner + `hasPasscode()` + an unexpired
`docscan-un:{document}:{user}` cache entry). `POST /unlock` wrong code → 422
*That passcode is not right.*, and after `passcode.max_attempts = 5` tries the attempt throws
*Too many tries. Wait a few minutes and try again.* until `passcode_locked_until` passes.
`POST /lock` only forgets the window; the hash survives.

### A share link

```
open ──► uses++ per read ──► closed by any one of:
   · revoked_at set by the owner          → "This link was withdrawn by whoever shared it."
   · expires_at in the past               → "This link has expired."
   · uses >= max_uses                     → "This link has reached its limit."
   · password wrong max_password_attempts → max_uses is forced down to the try count, so the
                                           guessing run closes the link itself
```

Every refusal is a 422 with a sentence, from `DocScanShare::closedReason()` — a revoked link, an
expired one, a spent one and a wrong password are four different messages, and the reader deserves
the one that applies. An unknown token says *This link does not exist any more.* and nothing else: it
does not distinguish a token that never existed from one that was withdrawn. If the underlying
document is passcode-locked, the link doors answer 403 *The owner locked this scan with a passcode.*
— a share is not a way around a lock.

### A review seat

```
invited ──accept──► accepted ──(role view | comment | edit)──► write guard, comment guard
    │                  │
    └──decline──► declined   ·   owner DELETE /reviews/{id} removes the seat   ·   expiry passes → treated as closed
```

`mayEdit()` = accepted **and** `role = edit`; `mayComment()` = accepted **and** `role != view`.
Answering an invitation is the invited member's door alone (403 *Only the member invited can answer
an invitation.*).

### An export row

```
create (path='pending', status=pending)
   ├── render ok ──► status=ready, real path, bytes, mime, expires_at = now + ttl_minutes
   │                     │
   │                     ├── superseded by a newer build → old bytes deleted, status=failed
   │                     │                                  'Superseded by a newer export.'
   │                     └── expires_at passed → isReadable() false → download 404
   └── render threw ──► status=failed + error, and the exception still surfaces
docscan:prune-exports (hourlyAt(41)) → bytes removed, row removed
```

A row whose `path` is still the literal `pending` never had bytes, so the sweeper retires the row
without touching storage. A copy saved into `cloud-storage` is different bytes on the locker's disk
and survives every sweep.

---

## 4. The page PATCH, in order

One door carries five independent things, and the order inside `DocScanService::updatePage()` is the
order the pixels need:

1. **`quad` / `rotation` / `filter` / `enhance`** — geometry and look, stored as columns, applied on
   the next render from the original.
2. **`render`** — the phone's own composited page. Stored verbatim as `processed-{position}` and
   *not* re-processed; the geometry columns stay so the member can still throw the client render
   away and get a server one back.
3. **`watermark` / `watermark_tile`** — see below.
4. **`annotations`** — normalised per mark (`kind` in `ink|highlight|box|text|stamp|signature`,
   points clamped to `0..1`, colour only `#RRGGBB`, width 1..60, text ≤200, list capped at
   `max_annotations_per_page`), and a `signature_id` on a mark must belong to the viewer or it is
   dropped to `null`.
5. **`signature_id`** — same ownership test at page level.

The watermark block is the one place where a request can name a stored file, so it is written to
fail closed:

- `watermark_tile` present → `storeTile()` accepts only bytes that decode as PNG, are ≤ 2 MB and
  measure 8..1600 px on both edges; anything else stores `null`.
- `watermark` map present without an upload → the stored tile is dropped (a tile belongs to the words
  it was drawn for) and the retired file is deleted.
- `watermark` map present with a `tile` key → **that key is ignored**; only an upload can name a
  path. Otherwise a watermark field becomes a reader for other members' files.
- neither present → the existing tile and text survive untouched.
- `text` is `Str::limit(trim(...), 60)` and, with no tile, blank text clears the mark entirely.

---

## 5. Error codes

| Code | When | Example message |
|---|---|---|
| 401 | a link comment door with no member attached | *Sign in to Atutu to leave a note on this scan.* |
| 403 | passcode hides pages | *Enter the passcode to read this page.* |
| 403 | write without the `edit` role | *You were invited to read this scan, not to change it.* |
| 403 | share/delete/bundle reserved to the owner | *Only the owner of this scan can share it.* |
| 403 | link flags off | *The owner did not allow downloading this scan.* |
| 403 | a premium kind on a free owner's link, or bundle without the tier | *Bulk downloads are part of the premium scanner.* |
| 404 | id not in this viewer's library, page not in this document, dead file, unknown folder/signature/comment | *That scan is not in your library.* |
| 422 | validation, wrong passcode, spent/closed link, nothing to bundle | *Nothing could be assembled. Each scan needs at least one page.* |
| 429 | any throttle: `user-api`, `media`, `messages`, `orders`, `pay-code`, `wallet-pin`, `60,1`, `10,1`, `20,1` | platform envelope |
| 500 | an export assembled to nothing | *The file could not be assembled on this server.* |
| 503 | `ATUTU_DOCSCAN_ENABLED=false`, on both groups | *The document scanner is switched off on this server right now.* |

Quota refusals arrive as 422 with the same sentence whatever ceiling was hit
(`DocScanQuotas::ceilingName()`), so a member learns which wall they reached:
*saved documents*, *storage*, *pages in one document*, *collaborators on one document*,
*share links on one document*, *text extractions today*, *passcode-locked documents*,
*exports without the Atutu watermark*, *multi-document exports*.

---

## 6. Capability contracts

`CapabilityRegistry` auto-discovers `app/Modules/*/Platform/*.php`, so both handlers are live the
moment they exist. They are the only cross-app surface: no other module reads a `docscan_*` table.

**`doc-scanner.find`** (`FindScans`) — rules
`{q: required 2..120, doc_type: nullable in TYPES, limit: 1..20}`. Matches title, number and
**extracted page text** inside the actor's own rows; returns ids, numbers, titles, types, page counts,
`has_text`, `locked`, `is_credential`, `updated_at` — never a picture, and a locked scan is listed
with `locked: true` so the member can go unlock it rather than wondering why a result came back empty.
Empty result is `ok` with *No scan matches that search.*

**`doc-scanner.text`** (`ReadScanText`) — rule `{document_id: required}`. 404 for a scan outside the
actor's library, **denied** for a passcode-locked one (*This scan is locked with a passcode. Open it
in the scanner first.*) because a capability call renders on a screen, and the member who locked the
scan said they did not want its content on one. Otherwise returns the document header, the joined
`body`, and per-page `{position, chars, text}`.

`consumes(): ['chat.share']` is the reverse direction: handing a scan to a colleague posts its card
into a conversation the member already belongs to, through Chat's own door.
