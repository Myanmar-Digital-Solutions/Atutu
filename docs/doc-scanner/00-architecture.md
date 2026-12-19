# DocScan architecture

Everything here was read out of the tree on 2026-12-19 and is contradicted by nothing in
`tests/Feature/DocScan{Module,Http,Manifest}Test.php`. Where a decision has a cost attached,
the cost is named.

---

## 1. The shape of the code

| Layer | Files | What lives there |
|---|---:|---|
| `app/Modules/DocScan/Models` | 8 | one row per folder, document, page, signature, share, review, comment, export |
| `Http/Controllers` | 9 | eight door-keepers plus `DocScanBaseController`, which owns viewer resolution, the passcode window and the write guard |
| `Http/Resources` | 8 | the JSON each door returns; no controller hand-builds a scan |
| `Http/Middleware` | 1 | `EnsureDocScanEnabled` |
| `Support` | 9 | `DocScanService`, `DocScanStorage`, `ScanEnhancer`, `ImagePdf`, `OcrService`, `DocScanTextService`, `DocScanShareService`, `DocScanQuotas`, `DocScanNotifier` |
| `Support/Manifests` | 1 | `DocScannerManifest` — the launcher tile, links, capabilities |
| `Platform` | 2 | `FindScans`, `ReadScanText` — the broker-facing half |
| `Console/Commands` | 1 | `docscan:prune-exports` |
| migration | 1 | `2027_05_23_000001_create_docscan_tables.php` (see [01-schema.sql](01-schema.sql)) |

The division that matters: **controllers decide permission, services decide truth, `ScanEnhancer`
touches pixels.** No controller calls GD.

---

## 2. Storage layout

`DocScanStorage::path()` builds every key as

```
docscan/{user}/{document}/{stem}.{ext}
```

with the stem sanitised to `[A-Za-z0-9._-]` (anything else becomes `_`, and an empty stem becomes
`page`). The member id is the first segment on purpose: account erasure is one recursive remove,
and a misconfigured public disk leaks a directory per person rather than a directory per paper.

| Stem | Written by | Contents |
|---|---|---|
| `original-{position}` | `putUpload()` on page capture | the untouched photo, in its own container (`jpg`/`png`/`webp`/`heic`) |
| `processed-{position}.jpg` | `storage->put()` inside `render()` and `storeClientRender()` | the page as the member agreed to it |
| `thumb-1.jpg` | `syncCounts()` when the cover is rebuilt | 420px JPEG of page one |
| `signature-{random}` | `DocScanService::storeSignature()` | the drawn plate, transparent PNG — under document **`0`**, because a plate outlives any one scan |
| `watermark-{position}.png` | `storeTile()` | the tile the member's phone drew |
| `export-{filename}` | `putExport()` | a finished PDF / JPEG / TXT / ZIP |

`put()` also hands the new file to the platform's media scanner (`ScansMedia::queueMediaScan()`);
`putExport()` deliberately does not — an export is a derived copy of bytes that were already
scanned, and queueing it again would double the virus-scan bill for one upload.

Reads never go through a public path. Every byte leaves through
`GET …/image`, `GET …/cover`, `GET …/download` or the anonymous link doors, so the visibility
rules and the passcode cannot be walked around by guessing a filename. `DocScanStorage::url()`
exists for disks that can sign a temporary URL, and returns `null` (not a public path) when they
cannot.

---

## 3. Original, processed, and where geometry lives

A page stores both files. **Re-processing always starts from `original_path`**:
`render()` reads the untouched photo, warps it, filters it, stamps and waters it, then overwrites
`processed_path`. That is what makes a second crop possible without the second edit compounding
the first — a scanner that renders from its own last render degrades one edit at a time.

Geometry lives on the row, not in the pixels:

- `crop` = `{"quad": [[x,y],[x,y],[x,y],[x,y]]}` in the **original image's pixel space**, authored
  while the photo was still unrotated (`DocScanPage::quad()` returns the fallback full frame when
  the stored quad is missing or insane, so a corrupt row loses the crop rather than the page).
- `rotation` is one of `0|90|180|270`, normalised on write (`normalizedRotation()`).
- `filter`, `enhance`, `watermark`, `annotations`, `signature_id` are all re-applied per render.

`storeClientRender()` is the exception and it is honest about being one: when the phone has drawn
ink on the page, its pixels are stored verbatim, because the server has no Burmese text engine and
no finger. The geometry columns stay on the row anyway, so the member can still discard the client
render and re-run the server pipeline from the original.

---

## 4. The GD pipeline

`ScanEnhancer` is the only class in the module that opens an image.

| Method | Job |
|---|---|
| `detectQuad(bytes)` | downscale to `binarise_max_edge`, sample a luminance grid over `STRIPS = 96` slices, take the bright cells, and return the four corners of the paper — or `null` when the desk and the page cannot be told apart |
| `process(bytes, quad, rotation, filter, enhance)` | warp → cap to `max_edge` → rotate → filter → re-encode at `jpeg_quality`; returns `{bytes, width, height, mime}` with `mime` always `image/jpeg` |
| `thumbnail(bytes, maxHeight)` | the cover raster |
| `fitBytes(bytes, maxEdge)` | shrink an upload or a signature without touching its look |
| `stamp(pageBytes, signaturePng, at, opacity)` | paste the plate at `at = {x, y, w}` (page fractions) |
| `watermark(pageBytes, tilePng, watermark)` | repeat one tile across the page |

Filters are `none | magic | color | black_white | grayscale | lighten | darken | blueprint | doc_mode`
(`DocScanPage::FILTERS`). `magic` and `doc_mode` binarise; the enhancer flattens the background to
white first so a photograph of paper on a brown desk reads as paper.

The watermark half is a **tile repeater, not a text renderer**. GD's bitmap font has no Myanmar
shaping, so `watermark()` cannot draw ကျွန်တော် at all; it fades the incoming PNG
(`fade()`), tilts it (`tilt()`), and walks a lattice across the page:

```
step   = max(120, spacing)          // floor, so one huge glyph cannot become the "watermark"
rise   = -tan(angle) * step         // the lattice climbs as it runs right
offset = step / 2 on alternate rows  // a brick pattern, harder to crop out than a grid
```

Opacity is clamped to `0.05..1.0` and applied as an alpha floor of `127 * (1 - opacity)`.

---

## 5. Watermark and signature, end to end

The contract that four layers now agree on:

| Field | Range | Default | Who owns it |
|---|---|---|---|
| `text` | ≤ 60 chars, trimmed | — | the member's words; GD draws them only when they are Latin |
| `watermark_tile` | PNG upload, ≤ 2 MB, 8..1600 px per edge | — | the phone draws the glyphs (`DocScanFiles.watermarkTile()`) |
| `opacity` | `0.05..1.0` | `0.18` | server |
| `spacing` | `120..900` | `320` | server |
| `angle` | `-90..90` | `-30` | server |

Three rules worth stating because they are security, not cosmetics:

1. **A path in the JSON map is never believed.** `watermark.tile` is written only by
   `storeTile()` from an uploaded file. A request that puts
   `docscan/{other}/{doc}/original-1.png` in the map changes nothing — otherwise a watermark
   field becomes a way to read another member's file through the render pipeline.
2. **A tile is owned by its words.** A PATCH carrying a `watermark` map without an upload drops the
   stored tile and deletes the retired file; a PATCH saying nothing about the watermark keeps it.
   `removePage()` takes the tile with the page.
3. **The free tier always carries the deterrent.** `render()` stamps an `ATUTU` tile for a free
   member whatever their row says, and a member's own tile is stored but unused until the tier
   allows it. A paid page with a dead tile path falls back to its own words rather than to Atutu's
   branding.

Signatures are rows in `docscan_signatures` (owned PNG, `name`, `is_default`) referenced by
`pages.signature_id`. **There is deliberately no foreign key**: deleting a plate must not delete or
orphan a signed page, so a missing plate simply stops the stamp. Placement comes from the page's
own `signature`-kind annotation rect via `DocScanService::signatureSpot()` — default
`{x: 0.55, y: 0.72, w: 0.4}`, clamped to the page — because the client that positioned the plate
should not have to send a second description of the same gesture.

---

## 6. Text extraction

`OcrService` is a thin, honest wrapper over the AI gateway already in Settings → Integrations. It
asks the container for an `AiClient` and uses it only when it is also an `AiVisionClient`.

| Status | Meaning | Carries text? |
|---|---|---|
| `ok` | the model looked and found words | yes |
| `empty` | the model looked and found none (its own `note` is kept as the reason) | no |
| `unavailable` | this deployment has no vision-capable provider, or `ATUTU_DOCSCAN_OCR=false` | no |
| `failed` | the provider was reached and could not deliver | no |

`availability()` returns the sentence a member reads — *"The AI provider in Settings › Integrations
cannot read images. Choose a vision-capable one to enable text extraction."* — and no path in this
module turns `unavailable` into an empty string, because a blank `ocr_text` on a page that was never
sent to a model reads as "your document is blank". That is the one wrong answer a scanner must not
give, and `tests/Feature/DocScanModuleTest.php::test_a_provider_that_cannot_read_images_says_so_instead_of_inventing_words()`
holds the line.

Languages are `my`, `en`, `my+en` (default from `ATUTU_DOCSCAN_OCR_LANG`). The page is shown to the
model at `ocr_max_edge` (1400) rather than at stored resolution. Boxes beyond 400, or a reply longer
than 60,000 characters, are treated as the model having misunderstood the task. Blocks come back in
the page's own `0..1` space so a tap in the viewer can highlight a word without knowing what size the
model was shown.

`DocScanTextService` owns the budget: `run()` (one page) and `runDocument()` (every page) spend
`ocr_pages_per_day`, `counted()` decides which statuses cost a unit (a `failed` attempt does not
charge the member for the provider's bad day), and `rollUp()` writes the document's `ocr_status` as
`none | partial | done | failed`.

---

## 7. Quotas and the entitlement rank

`DocScanQuotas` asks `EntitlementService::reaches($user, $rank)` — the platform's flattening of
Mingalarpar cards and membership plans — and never names a price. `premium_rank <= 0` disables the
gate entirely, which is what a deployment with no plans should see: no wall to buy past.

Ceilings (`KEYS`) are `documents`, `storage_mb`, `pages_per_document`,
`collaborators_per_document`, `share_links_per_document`, `ocr_pages_per_day`; switches (`FLAGS`)
are `passcode`, `watermark_free`, `batch_export`. Both columns live in `config/atutu.php`
(see the table in [README.md](README.md#environment)), because how much identity-document storage a
shared server can carry is an operator's decision, not a constant. `ceilingName()` gives every
refusal the same wording whatever ceiling was hit, and `plan()` returns
`{premium, source, label, rank, premium_rank, expires_at, limits, used}` — a quota screen with no
numerator is decoration.

`pages_per_document` is read first and `ATUTU_DOCSCAN_MAX_PAGES` only fills a zero, so the tier
table stays authoritative.

---

## 8. Locks, links, colleagues

**Passcode.** `docscan_documents.is_locked` plus `passcode_hash` (bcrypt) and `passcode_set_at`.
`hasPasscode()` means *both* are set, and page visibility is decided in two steps
(`DocScanBaseController::maySeePages()` → `DocScanDocument::revealsPages()`): a **non-owner** sees
pages whenever `is_locked` is false — an accepted reviewer with the `edit` role is not asked for a
code they were never given — while the **owner** is gated by their own code. Typing it opens a
per-member window (`Cache` key `docscan-un:{document}:{user}`, `ATUTU_DOCSCAN_UNLOCK_MINUTES`,
default 10) rather than unlocking the document, so reading a twelve-page contract asks once.
`POST …/unlock` without the right code answers 422 *`That passcode is not right.`*, five failures
inside `passcode.lockout_minutes = 10` close the door, and `POST/DELETE …/passcode` require the
premium tier. `lock` closes the window without removing the code, which is what leaving a phone on a
counter needs.

**Share links.** `DocScanShareService::token()` returns
`Str::upper(bin2hex(random_bytes($bytes)))` with `$bytes` clamped to `8..20` (default 18, so 36
characters) and retried on collision — the column is 40 and this string is an anonymous reader's
whole authentication, so half of it would be 72 bits. The route constraint is
`[0-9A-F]{16,40}`, so a token cannot be a slug. A link carries optional `password_hash`,
`expires_at`, `max_uses`, and its own guessing lockout (`share.max_password_attempts = 5`,
`share.lockout_minutes = 15`). `open()` is the only way
in and it never distinguishes "no such token" from "revoked" to an outsider;
`tests/…/test_an_unknown_token_is_refused_without_leaking_anything()` asserts that. The anonymous
doors are `GET /docscan/links/{token}`, `GET …/pages/{page}/image`, `GET …/download`, and
`POST …/comments` — the last resolves an *optional* viewer so a signed-in member commenting through
a link gets their name rather than an alias.

**Reviews.** `docscan_reviews` seats a colleague with `state invited | accepted | declined`, and
`may_edit` decides whether they may change pages or only read them. An invite reaches a member by
user id or phone number, notifies through `DocScanNotifier` (`docscan.review_invited`), and the
invitation list is one of the two lines under the launcher tile. `comments` anchor to a page
(`page_id`, nullable) and notify with `docscan.commented`.

---

## 9. Exports and retention

`DocScanExportService::build()` returns a row, not a streamed response, so "the PDF I sent on the
4th" is a thing the member can come back to. `options.signature` is
`md5(kind | rotate | pageId:displayBytes():updated_at …)` — a fingerprint of exactly the inputs that
would change the pixels — so a re-ask whose pages have not moved returns the same row instead of
rendering twice, provided the old bytes are still on disk (`stillThere()` rejects the `pending`
placeholder). A fresh build replaces the superseded row's bytes and marks the old row `failed` with
`Superseded by a newer export.` — never a silent overwrite.

Kinds: `pdf` (via `ImagePdf`, which reads each JPEG's SOF marker for its real size and writes a
1.4 document — no Ghostscript, no Composer dependency), `jpeg`, `txt` (the extracted words, with the
document header), `zip` (premium batch, `exports/bundle`, up to `export.batch_max` scans, streamed
and *not* stored as a row because a bundle spans documents and an export row belongs to one).

`prune()` — run by `php artisan docscan:prune-exports`, scheduled `hourlyAt(41)` in
`routes/console.php` — removes the bytes of every export that stopped being readable
(`expires_at < now`) plus every row older than `export.keep_days`, including the half-built
`pending` rows a crashed render leaves behind. It is written so a member's saved copy in
`cloud-storage` survives: `CloudFileService::saveSubject()` copies the file onto the locker's own
disk, so a swept export and a kept export are different bytes.

---

## 10. Platform wiring

- **Kill switch.** `EnsureDocScanEnabled` wraps both route groups and answers **503** with
  *`The document scanner is switched off on this server right now.`* — not 404, because a scanner
  that has been switched off for maintenance is a different message to a client than a scanner that
  does not exist. Stored scans are untouched.
- **Two doors.** `routes/api.php:4331` (anonymous `docscan/links`) and `:4350` (member library,
  `auth:sanctum` + `token.ability:mobile` + `RejectBannedUsers` + `TouchLastSeen` + `throttle:user-api`).
  35 paths / 50 operations, mounted under both `/api/docscan` and `/api/v1/docscan` by
  `bootstrap/app.php:75-81`.
- **Manifest.** `DocScannerManifest`: slug `doc-scanner`, position 51, accent `#0EA5E9`, icon
  `scanner`, delivery `native` (a bundle cannot hold a shutter), 10 links, entity
  `docscan.document`, related apps `cloud-storage, bills, wallet, jobs, chat`, two notification
  routes, and `statusFor()` answering *scans to read* then *invites waiting on you*.
- **Capabilities.** `CapabilityRegistry` auto-discovers `app/Modules/*/Platform/*.php`, so
  `doc-scanner.find` (`FindScans`) and `doc-scanner.text` (`ReadScanText`) are live without a
  registration line. Both answer only about the actor's own rows; `find` returns ids and titles and
  never a picture; `text` **refuses a locked scan** rather than reading over the member's shoulder,
  because a capability call is a screen. `consumes()` declares `chat.share` — handing a scan to a
  colleague posts its card into a conversation the member already belongs to.
- **Cloud locker.** `CloudOrigins::TYPES['docscan_export']`, described only for a `ready` row with
  a path, accessible only to its owner, metered by `ATUTU_CLOUD_METER_DOCSCAN`.
- **No browser half, on purpose.** `delivery = native` means `public/web/app.js` has no
  `buildDocScan`: the tile is listed and coloured (`MODULE_PALETTE.docScanner`, and its Burmese
  search synonyms), but the view dispatcher at `app.js:9062` matches `view.name` against the cases
  it built, and with no scanner case the tap reaches the `default:` at `app.js:10181` —
  `buildMiniHome()`, the mini-app home. That is the honest outcome: the PWA has no shutter to open,
  and a screen of a scanner that cannot photograph paper would be worse than returning to the
  launcher. `MiniAppResource` already carries `delivery`, so a web-side gate has the field to read.

---

## 11. What this module does not do

Fax to other countries (no Telnyx or eFax credentials exist on this deployment, and there is no fax
route to pretend otherwise), third-party sync to Box/Drive/Dropbox/OneDrive/Evernote (needs
per-provider OAuth apps; Atutu's own locker is the target), and server-side print jobs (iOS and
Android print through the OS share sheet from the exported file). See
[README.md](README.md#scope-stated-plainly).
