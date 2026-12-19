# DocScan on the phone

`Mobile/lib/features/docscan` — 16 Dart files, 10,255 lines, read out of the tree on 2026-12-19.
Everything here is what the screens actually do; where a screen does not reach a door the server
already has, that is said in [§12](#12-what-these-screens-do-not-reach-yet) rather than smoothed over.

The division of labour, stated once because every section below follows it: **the phone owns the
shutter, the ink and the file it hands to another app; the server owns the warp, the filters, the
PDF, the permission and the truth.** `DocScanFiles` never "enhances" an image — there is no
second copy of the scanner's judgement on the handset.

---

## 1. How the vertical opens

| Wire | Where |
|---|---|
| Launcher tile | `features/miniapps/presentation/pages/mini_apps_page.dart:210` — `'doc-scanner' => DocScanShell(accent: miniAppTileColor(app))` |
| Accent | `module_palette.dart:74` `'docscanner': '#0EA5E9'`, aliases `scanner`/`scans` (`:131-132`); the feature's own fallback is `docScanAccent = Color(0xFF0EA5E9)` (`docscan_widgets.dart:13`), so the tile, the hero and the progress bars are one blue whether or not the palette row arrived |
| Icon | `miniapps_widgets.dart:151` `'docscanner' => Icons.document_scanner_rounded` — the same word the server manifest puts in `icon` |
| Delivery | `native`: the manifest says so because a downloaded bundle cannot hold a shutter |

There is no route entry for the scanner. The tile is the door, and the tile links
(`DocScannerManifest::links()`, 10 of them) carry `defaults: ['tab' => …]` and ids like
`document_id` that the launcher switch does not read — `DocScanShell(initialTab:)` exists and
accepts `0|1|2`, and nothing passes it today. See [§12](#12-what-these-screens-do-not-reach-yet).

---

## 2. Screen census

| File | Lines | Job |
|---|---:|---|
| `presentation/docscan_shell.dart` | 62 | three tabs over one controller: shelf, shutter, signature desk |
| `presentation/pages/docscan_library_page.dart` | 638 | the shelf: filters, folders, cards, the action sheet's caller |
| `presentation/pages/docscan_capture_page.dart` | 752 | the shutter: target, corner cutter, rotation, look, upload |
| `presentation/pages/docscan_document_page.dart` | 555 | one scan in five tabs — pages, words, files, links, team |
| `presentation/pages/docscan_markup_page.dart` | 1,023 | the page editor: pen, highlighter, box, note, look, watermark |
| `presentation/pages/docscan_sign_page.dart` | 603 | the plate desk: finger pad, photographed plate, the shelf of saved ones |
| `presentation/pages/docscan_link_page.dart` | 460 | the anonymous door drawn with the app's own chrome |
| `presentation/widgets/docscan_panels.dart` | 619 | the words panel and the built-files panel |
| `presentation/widgets/docscan_links_panel.dart` | 404 | issuing links and listing the ones already handed out |
| `presentation/widgets/docscan_team_panel.dart` | 604 | seats, invitations, notes |
| `presentation/widgets/docscan_actions.dart` | 463 | the verbs a scan offers without opening it |
| `presentation/widgets/docscan_widgets.dart` | 997 | accent, empty states, cards, fields, the passcode sheet |
| `presentation/docscan_providers.dart` | 644 | reads, image caches, and every write aimed at the right screen |
| `data/docscan_repository.dart` | 913 | the 50 operations, typed |
| `data/docscan_files.dart` | 334 | the phone's own pixels and file handoff |
| `domain/docscan_models.dart` | 1,184 | the server's resources as objects |

---

## 3. The shelf

`MiniAppHero` carries the two beginnings: **Scan** (jumps to the shutter tab — the shell passes
`onCapture: () => _go(1)`) and a typed note (`createDocument(docType:, source: 'manual')`, whereas
the shutter creates with `source: 'scan'`).

Everything below the hero is one `DocScanQuery` value, so a search box, a type chip, a folder tap
and the "to review" switch all invalidate the same page (`docscan_providers.dart:29-87`):

| Control | Query field | Note |
|---|---|---|
| Search field | `search` | runs on the server, `pages.ocr_text` included — "the electricity bill from March" is a question about words the member never typed as a title |
| Scope switch | `scope` | `mine` / `review` |
| Status chip | `status` | `draft` / `ready` / `archived`; `mine` hides archived unless asked |
| Type chip | `type` | the 15 kinds, in the server's own order (`kDocTypes` mirrors `DocScanDocument::TYPES`) |
| Starred | `favorite` | |
| Folder | `folder` | all · a folder · `unfiled · N`, plus a manager that creates (name ≤ 60), renames, deletes with the count it will unfile, and marks a folder top-level or a child |

Any filter change sends the list back to page one; only the pager moves it on
(`copyWith`, `docscan_providers.dart:63-67`). The page tails live in a local `_pages` map keyed by
page number and dropped the moment `filterKey` changes, so page 4 of one search can't be appended to
page 1 of another; ids are deduped on the way to the list. `RefreshIndicator` re-reads the shelf and
the plan together (`docscan_library_page.dart:84`).

Two empty states, decided by `isFiltered`: a filter that matched nothing says so and offers
"clear", a phone that has never taken a picture offers the shutter. A failed read is a retry card,
not an empty shelf.

The card wears a padlock rather than an error when `locked` is true — the cover fetch answers `null`
for a refusal (`_imageBytes`, `docscan_providers.dart:152-160`), which is the difference between "you
have to unlock this" and "this scan is broken".

Long-press / overflow opens `docScanActions` (§6 of [02-api-state-machine.md](02-api-state-machine.md)
lists the server side). The sheet offers **only verbs the caller's `abilities` would honour** —
`write` for rename, kind, folder, archive, passcode; `share` for links; `destroy` for delete — and a
scan whose pages are still behind a code gets the unlock door rather than a rename. Each write closes
the sheet as soon as the server answers, so the invalidated library behind it is what the member
sees; a refusal lands as a snack bar carrying the server's own sentence.

---

## 4. The shutter

The order is: choose the scan, take the picture, cut the corners, send.

- **Target.** A sheet over the loaded shelf listing recent scans *that are not locked* plus "new
  scan" → the type picker. A locked scan is absent on purpose: `addPage()` on a locked document
  403s, and an editor that cannot see what it is adding to should not offer the door.
- **Capture.** `DocScanFiles.shoot()` / `pickFromGallery()` at `maxEdge: 1600` — the server's own
  stored edge, so the phone is not shrinking a page the member will later crop into. The untouched
  photo is the one thing a re-crop a month from now needs.
- **Size** comes from `ui.instantiateImageCodec`, not `decodeImageFromList`: a body the codec rejects
  never calls back, and the crop screen would sit waiting for corners it can no longer draw
  (`docscan_capture_page.dart:145-158`).
- **Corners.** Four handles dragged in the picture's own `0..1` space, painted through the same
  quarter-turn the preview takes. The stored quad is in the *unrotated original's pixel space*
  ([00-architecture.md §3](00-architecture.md)), and the server warps before it rotates — so the
  cutter is drawn on the rotated preview but authored against the unrotated frame.
- **Auto-crop** chip is offered only while no corners have been drawn: the send is
  `autoCrop: _quad == null && _autoCrop`. A quad the member drew is their cut, and the edge finder is
  turned off rather than left to overrule it.
- **Turn / look**: rotate chip in 90° steps, and a filter strip fed by `kFilters`, which is
  `DocScanPage::FILTERS` (`none, magic, color, black_white, grayscale, lighten, darken, blueprint,
  doc_mode`) with an unknown value printed as its own name.
- **Before the upload**, if the plan's `pages_per_document` and the scan's current page count are
  *both* known and equal, the screen says the shelf is full (`docscan.capture.atMaxPages`). A plan
  that has not loaded says nothing — no invented number.
- **Send** is one multipart `POST …/pages` with byte progress from Dio drawn as a
  `LinearProgressIndicator`. Failure keeps the shot in the viewfinder so it can be retried; success
  clears it, refreshes the scan, and invalidates the shelf and the plan.

**There is no offline queue here on purpose: a page is either on the server or it is still in the
viewfinder** (`docscan_capture_page.dart:21-23`). A list of "pending" shots the app retries by itself
would be a second copy of the scanner nobody can trust — and a page that quietly never arrived is the
one failure a scanner of identity documents cannot afford to hide.

---

## 5. One scan

Five tabs — `Pages · Text · Files · Links · Team` — all reading one `docScanDocumentProvider(id)`, so
the count on the cover and the count under Files cannot disagree.

- `needsUnlock` (the request was answered *behind* the code: no pages, no cover, no text) replaces
  the page grid with a lock card and a digit-only sheet; the server decides whether the code was
  right, and a wrong one shows the server's sentence, including *Too many tries…* after five.
- Setting a passcode is a digit field capped at 12 (the server strips non-digits and asks for at
  least `passcode.length`, default 6); removing one is a confirm, and `POST …/lock` closes the window
  without forgetting the code.
- **Pages tab**: a grid of tiles, each opening the editor, plus a reorder mode
  (`ReorderableListView` → one `POST …/pages/order` with all ids) and a delete verb with a confirm.
  The add-pages FAB is gated on `abilities.write` **and** not needing unlock.
- **Links tab** is the owner's door; a reviewer gets the reason, not a form
  (`docscan.links.notYours`).
- Thumbnails: `DocScanPageThumb` asks the `?thumb=1` variant of the page-image door **only for the
  leading page**. That query hands out the document's single stored 420 px cover, not a per-page
  raster — asking for it on page four would paint page one on every tile of a twelve-page contract.
  Cost of the honest version: a strip of other pages fetches their own render (max edge 1600,
  `Cache-Control: private, max-age=600`), which is a few hundred kilobytes per visible tile rather
  than per page in the scan, because the grid and the reorder list build tiles lazily.

---

## 6. The page editor

The order of the two writes **is** the contract of this screen (`docscan_markup_page.dart:632-718`):

1. If the *look* changed (filter, turn, watermark map, plate) — draw the watermark's words into a
   tile, send the look PATCH, then **fetch the pixels that came back**.
2. If the *marks* changed, or the look did — bake the marks onto those pixels and send them as
   `render` with the annotation list.

Why: a server render rebuilds from the original and therefore drops whatever the member drew, and
the server refuses marks without pixels because it has no Myanmar text engine. Sending marks alone
would keep the old geometry; sending one combined write would composite the ink onto pixels the
server was about to throw away. The page the member approved is the page the server keeps. If the
re-fetch comes back empty the write stops with `docscan.mark.noPixels` rather than saving a blank.

| Tool | Detail |
|---|---|
| `ink` | freehand polyline, 4 colours (`#111827 #DC2626 #1D4ED8 #047857`), thickness slider 1..40 (default 6) |
| `highlight` | same stroke path, width pinned at 40 and drawn translucent |
| `box` | two opposite corners → a rect mark |
| `text` | a note tapped onto the page, ≤ 200 chars (`maxLength: 200`) |
| look chips | filter strip, rotate, the page's plate, the watermark sheet |
| watermark sheet | text ≤ 60 (hint `ATUTU`), opacity 0.05–1.0, spacing **120**–900, angle −90..90, and an explicit "off" |

The slider ranges are the server's normalisation range on purpose — a handset that allowed spacing 20
would produce a page the GD tiler silently re-floors to 120, and the member would see a different
page than the one they set.

The plate picker lists the member's own saved plates (their pixels come from
`docScanSignatureImageProvider`); choosing one writes `signature_id` and the server positions it from
the page's `signature`-kind rect ([00-architecture.md §5](00-architecture.md)).

**Crop is not re-editable here.** The quad is authored while the photo is in the viewfinder; the
editor's look write sends filter/rotation/watermark/plate only, even though `PATCH …/pages/{page}`
accepts `quad`. See [§12](#12-what-these-screens-do-not-reach-yet).

---

## 7. The signature desk

Third tab, because a plate is drawn once and used on many pages.

- The pad holds strokes in its own `0..1` space. `DocScanFiles.renderSignature()` scales them onto a
  **1200 × 420** picture and encodes PNG, so a signature drawn at 320 logical pixels arrives as a
  crisp plate the server can stamp at any size — the drawing the member made is literally the picture
  that gets stamped.
- Undo, clear, and a delete-sweep for the whole shelf; save asks for a name (≤ 80).
- **From photo**: `pickFromGallery(maxEdge: 1200)` then `created_from: 'image'`. The multipart keeps
  the real filename, and the server now stores the plate under the extension its own mime implies,
  so a photographed JPEG is not filed as `.png`.
- The shelf row shows the plate, "default" when `is_default`, and verbs rename / make default /
  delete. Deleting a plate leaves every signed page alone — the pixels stay, the `signature_id` is
  nulled server-side.

---

## 8. Words, files, links, team

**Text panel.** `plan.ocrAvailable` / `plan.ocrReason` (from `data.ocr.{available,reason}`, which
`GET /plan` nests inside the row for that reason — `02-api-state-machine.md` §1.1) are read before
anything else, and when the deployment has no vision-capable provider the panel shows the server's
sentence in its own words rather than an empty box — `ATUTU_DOCSCAN_OCR=false` and "this provider
cannot read images" are different facts from "your paper is blank". Extract runs over the whole
document, with a force re-read, and each page can be extracted on its own. A page's text is editable
in place (`PATCH …/pages/{page}/text`), which is the member's correction of a misread.

**Files panel.** Four kind buttons (`pdf`, `jpeg`, `txt`, `zip`), each a `POST …/exports` returning a
row. The list is re-read on a 3-second timer **while any row is queued** (`docscan_providers.dart:188-201`)
— an export is done when the server says it is readable, not when a guess says it should be. Download
fetches bytes through the authenticated client, writes them under `Documents/DocScan/`, then hands the
file to `open_filex` or the OS share sheet; that share sheet is the print path, since there is no
server-side print job. Refusals (a spent link on the row, a ceiling) snack-bar the server's sentence.

**Links panel.** The create sheet is inline and collapsed by default, and carries `mode`
(`view`/`download`), expiry `1 / 7 / 30` days or none, a use cap or any, allow-download (default on),
allow-comment (default off), a password field and a note — the same fields the door validates, and the
200-character note ceiling is the server's, enforced by a refusal rather than a `maxLength` the phone
could outdate. When the plan has a `share_links_per_document` ceiling, the used/allowed line is printed
above the list. A closed link **stays on the row** with the server's own reason (`isOpen` pill,
`closedReason()`), because deleting it would hide a door that was switched shut; row verbs are copy
URL, open in-app, revoke.

**Team panel.** Invitations are listed *before* the reviewer list — it is the one row here that stops
working if it is ignored. Invite takes a phone number and a role chip (`view`/`comment`/`edit`,
default `comment`); the seat list offers withdraw, and `respondReview` invalidates the invite list as
well as the scan, since answering moves the row out of the invitee's own door. Notes are posted to the
scan, not to a page: the door takes `page_id` and an `anchor` point, the controller and repository both
pass them through, and the panel calls `comment(document.id, body)` — so a note names the paper rather
than the place on it.

**The link viewer.** `DocScanLinkPage` is the same door a browser would open, drawn with app chrome so
a tap in chat shows the scan rather than a web view. The password is sent as `X-Share-Password`, never
a query string the logs would keep, and the provider key includes it: a door and an opened room are
different documents, and reusing a refused fetch would show a viewer the page they were not let in to
see. Revoked, expired and wrong-password are three sentences, and the page shows the one that applies.
Download and comment appear only when the share allows them; commenting without a session says
*Sign in to Atutu to leave a note on this scan.*

---

## 9. The phone's own pixels

| `DocScanFiles` | Does | Why it is the phone's job |
|---|---|---|
| `shoot` / `pickFromGallery` | `image_picker` at `maxEdge` (default 1600, 1200 for plates) | the shutter is not in a bundle |
| `renderSignature` | strokes → 1200 × 420 transparent PNG | the server has no finger |
| `watermarkTile` | words → PNG, floor 120 × 40, sized to the glyph run | GD has no Myanmar shaping, so the phone draws the mark the server repeats |
| `bakePage` | decodes the server's page, paints marks at native pixel size, re-encodes | marks must travel with their pixels |
| `saveLocal` / `exportDir` | writes under `Documents/DocScan/` | a file the member can open in another app |
| `share` / `openExternal` | `share_plus` with `XFile`, else `open_filex` | OS share sheet is also the print and fax-free path |

`watermarkTile` never exceeds what `storeTile()` accepts (PNG, ≤ 2 MB, 8..1600 px per edge), and it is
only called when there are words — empty text means the member cleared the mark, and the map alone
tells the server so.

---

## 10. State, caching and invalidation

| Provider | Disposes | Rule |
|---|---|---|
| `docScanPlanProvider` | autoDispose | read by every screen that could hit a wall, so a member is told before a shutter is pressed |
| `docScanQueryProvider` → `docScanDocumentsProvider` | autoDispose | one filter value drives one list |
| `docScanDocumentProvider(id)` | autoDispose family | the viewer, editor and share sheet share one object |
| `docScanCoverProvider(id)` | **not** autoDispose | a rename or star invalidates the list; a card whose picture blinks to a blank box reads like the scan was lost |
| `docScanPageImageProvider` | family keyed by `{document, page, stamp, thumb}` | `stamp` is the page's own `updated_at`, so re-cropped pixels cannot be served from the old fetch |
| `docScanSignatureImageProvider` | family by id | the row's path is never used as a URL |
| `docScanTextProvider` / `Shares` / `Reviewers` / `Comments` / `Exports` / `Signatures` / `Folders` / `Invites` | autoDispose | a refusal is a snack bar, not a spinner |
| `docScanLinkProvider` / `docScanLinkImageProvider` | family keyed with the password | see §8 |

Every write goes through `DocScanController`, which returns `null` on success or **the server's own
sentence** — so a ceiling reached reads as a ceiling, not as a crash. `_run` inspects the answer for
the document it names (`_documentId`) and refreshes exactly that scan's seven reads plus plan, shelf
and folders; `_on` is for writes whose answer names nothing (a delete, a lock, an extraction). Editing
page three therefore never blanks the library behind it. Capture and bulk download are deliberately
outside `_run`: one needs its own progress channel, the other outlives any spinner a screen should hold
a library under.

Auth, ban, throttle and the 503 kill switch are the shared `ApiClient`'s business; the scanner adds no
parallel error path, and `ApiException.message` is the string the screens show.

---

## 11. Words on the screen

334 `docscan.*` keys, present in both dictionaries (`core/l10n/l10n.dart`: `_en` 6,254 keys total,
`_my` 6,208 — the scanner is symmetric; the 46-key gap is pre-existing elsewhere). Strings the server
speaks are said once: `docScanLabel(context, 'docscan.kind', value)` prints a label only when the
dictionary has one, so a `doc_type`, filter or export kind added by a newer server shows its own name
rather than a missing key — a scan is never displayed without a title because of a string.

---

## 12. What these screens do not reach yet

Named because a reader of the API contract will look for them:

| Door that exists | State on the phone |
|---|---|
| `POST /docscan/exports/bundle` | the repository verb (`bundle()`) and the controller method (`fetchBundle`) are written; **no screen calls them**, so bulk download is API-only until the shelf grows a selection mode |
| `POST /cloud/files/save` with origin `docscan_export` | the server describes a ready export for the locker, and `cloud-storage` has `saveSubject()` on its side; no scanner row offers "keep a copy" yet, so bytes stay metered in one place only |
| `PATCH …/pages/{page}` with `quad` | accepted by the server; the editor exposes turn, filter, watermark and plate but not a re-crop of a stored page |
| `POST …/comments` with `page_id` + `anchor` | repository and controller carry both; the team panel sends a scan-level note, so no screen places a note on a page yet |
| tile links' `defaults.tab` / `document_id` | `DocScanShell(initialTab:)` exists, no caller passes it — every launch lands on the shelf |
| notifications `docscan.review_invited` / `docscan.commented` | delivered with `document_id`, and `openNotificationTarget` has no scanner branch, so tapping one opens the detail sheet without jumping to the scan (it navigates only when the notice carries a conversation) |

None of these are hidden by a stub or a disabled button that promises the opposite: the shutter, the
editor and the file rows do what the list above says they do.
