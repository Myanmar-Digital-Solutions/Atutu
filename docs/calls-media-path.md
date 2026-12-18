# Call media path — how a call is called a "Wi-Fi call"

**Added:** 2026-12-18 · **Code:** `app/Modules/Calls/Support/CallPath.php` ·
**Columns:** `database/migrations/2027_05_17_000001_add_call_media_path.php`

A call between two phones on the same network and a call across two carriers are different
things, and the difference is visible from the signalling alone. This is the rule the platform
uses to label it, and the contract a client follows to feed it.

Nothing here changes how a call connects. Calls are WebRTC and unbilled; the label only
describes a call that already happened.

## The four sources of evidence

| Source | What it proves | `path_source` |
| --- | --- | --- |
| Host candidates inside the SDP and each ICE candidate, read at `/calls/{call}/signal` | the actual local interface address of a phone → same /24 (or /64) for both peers means the media never left the building | `candidates` |
| The egress address of each participant's own requests | two phones behind one router present one public address | `egress` |
| `personal_access_tokens.ip_address`, then `devices.ip_address` from the last 15 minutes | where the callee was last seen, before they touch the call at all | `device` |
| What the client reports: its interface and the candidate pair `getStats()` selected | the only source that sees the radio, and the only one that sees a relay | `stats` |

Precedence, first match wins (`CallPath::derive()`):

1. any peer reported a **relay** pair → `remote` (`stats`) — TURN holds the media only when the
   peers could not find each other, so it outranks every earlier local read;
2. both peers' host candidates fall in **one segment** → `lan` (`candidates`);
3. both peers share **one egress address** → `same_nat` (`egress`, or `device` if one side came
   from a token or device row);
4. two **different** egress addresses, both seen live in signalling → `remote` (`egress`);
5. otherwise → `unknown`.

An address from a token or a device row can *match* but never *separate*: it is where that phone
was last seen, which is too stale to call a finished call remote. That is why step 4 requires both
addresses to have arrived on this call.

## `media_path` values

| value | meaning | `is_wifi_call` |
| --- | --- | --- |
| `lan` | one local segment saw both phones | yes, unless a peer said cellular |
| `same_nat` | one public address, so the media probably stayed inside | yes, unless a peer said cellular |
| `remote` | the call crossed the internet (including any TURN relay) | no |
| `unknown` | nothing that proves either way — a browser on another network reports this honestly | no |

`over_wifi` is separate from the path: `true` when some peer said Wi-Fi and none said cellular,
`false` when any peer said cellular, and `null` when nobody said anything — which is the normal
case in Chrome, where `navigator.connection.type` is `unknown`. `is_wifi_call` is
`(lan | same_nat) && over_wifi !== false`.

## Privacy

A LAN address names a home or an office. Nothing raw is stored: `calls.path_probe` keeps only
`hash_hmac('sha256', $value, config('app.key'))` of a **/24** (or /64 for IPv6) and of a public
egress address, which is enough to test equality between two peers and nothing else. No port, no
host part, no client-sent IP is persisted, and the peer never receives another phone's report —
`type: path` signals are read by the server and not relayed.

`169.254/16`, loopback and `fe80::/10` are ignored outright. A browser's mDNS candidate
(`a=candidate:… ab12cd34.local …`) simply fails to parse, so it contributes nothing rather than a
guess. `100.64.0.0/10` counts as local because a VPN or carrier-grade NAT overlay behaves like a
LAN for media.

## API contract

```
POST /api/v1/conversations/{conversation}/calls   { media, network_type? }
POST /api/v1/calls/{call}/accept                  { network_type? }
POST /api/v1/calls/{call}/signal                  { type: offer|answer|ice|path, payload, to_user_id? }
```

`network_type` ∈ `wifi | ethernet | cellular | unknown`; `unknown` and an absent field both mean
"no claim" and are never stored. A `path` signal carries `payload.pair_type` ∈
`host | srflx | prflx | relay` plus an optional `network_type`, and is not relayed to the peer.

Every call object (list, detail, and the `call.*` broadcasts) carries:

```json
{ "media_path": "same_nat", "path_source": "egress", "over_wifi": null, "is_wifi_call": true }
```

`docs/openapi.yaml` documents this as the `Call` schema.

## Client notes

**Web shell** (`public/web/app.js`): sends `network_type` on start and accept from
`navigator.connection.type`, sends one `path` signal per peer when
`pc.onconnectionstatechange` reaches `connected` after `pc.getStats()` names the selected pair's
local candidate type, and renders the badge in `#call-path` inside the call overlay. The badge
re-reads from `session.call` on each merge, so a `path` signal that changes the label updates the
overlay without another round trip.

**Flutter** (`lib/`, not in this repo) — the same three steps:

1. report the interface with the platform's connectivity plugin, mapped to
   `wifi | ethernet | cellular`; anything else sends nothing;
2. attach `network_type` to the start-call and accept bodies;
3. once the peer connection reports `connected`, call `getStats()`, find the candidate pair with
   `selected`/`nominated` true, read `localCandidateId`'s `candidateType`
   (`host | srflx | prflx | relay`), and `POST /signal` with
   `{ type: "path", payload: { pair_type, network_type } }`. Report once per peer; a repeat costs
   a write only if it changes the label.

`flutter_webrtc` exposes real LAN addresses in its candidates, unlike a browser, so the SDP the
app already sends is enough for a `lan` verdict — no extra field is needed for it.

Steps 1–3 are the whole client side. In particular, **no `ip` field is wanted anywhere**: a
client-reported address is not stored, not hashed, and not consulted — the server already sees the
address a request arrived from, and a value the phone declares for itself proves nothing. An `ip`
key in a start, accept or signal body is simply ignored.

## What this does not do

- It does not make a cross-network call connect. `ATUTU_CALL_TURN_URL` is still empty
  (see `docs/calls-https-fix.md`), so mobile-data ↔ office-Wi-Fi calls never reach media at all;
  they end as `unknown`, not as `remote`, because nothing was ever observed.
- It does not bill anything. Calls carry no price, and a local path saves the platform nothing it
  was paying for.
- It does not label a call the caller's radio alone. One peer on cellular is enough to drop the
  Wi-Fi wording for the whole call.

## Verified 2026-12-18

- `php artisan test tests/Feature/CallPathTest.php tests/Feature/CallTest.php` → **30 passed,
  287 assertions**. The new file covers each rule above, including that only the keyed digest of
  a /24 lands in the row, that a `*.local` stub and a `169.254` address produce no LAN claim, and
  that a stale token address can match but never separate.
- `php artisan test tests/Feature/ApiDocsTest.php` → 8 passed.
- The three files as one lane → 38 passed, 311 assertions, so the pre-existing call
  tests and the OpenAPI contract gate still pass with the label wired in.
- `vendor/bin/pint --test app/Modules/Calls tests/Feature/CallPathTest.php` → PASS,
  16 files (those paths are not yet in the list CI enforces).
- Migration ran on this box's MariaDB; `calls.media_path`, `calls.path_source`, `calls.path_probe`
  are present.
- Not verified: the badge in a real browser (this workspace cannot grant `getUserMedia`), and any
  Flutter-side reporting, which lives outside this repository.
