# Call relay (TURN) — how a call crosses a network boundary

**Added:** 2026-12-18 · **Code:** `app/Modules/Calls/Support/TurnCredentials.php`,
`CallController::iceCredentials()` · **Route:** `GET /api/v1/calls/ice-credentials` ·
**Provisioning:** `scripts/ops/turn-relay.sh`

Calls are WebRTC. Atutu only ever carries the *signalling* (SDP and ICE candidates, through
Reverb); the audio and video go directly between the two phones, or — when they cannot find
each other — through a TURN relay. Without a relay, two phones on different networks
(cellular plus home broadband, most corporate Wi-Fi) never connect, which is the difference
between a demo on one SSID and a product.

A relay is metered bandwidth, and a permanent password sitting inside a distributed APK is a
bill someone else can run up. So the platform mints a credential per member that expires.

## The three modes

| `ATUTU_CALL_TURN_*` | What clients get | Use |
| --- | --- | --- |
| nothing set | STUN only. `GET /calls/ice-credentials` answers **503 `relay_unavailable`** | development on one LAN |
| `TURN_URL` + `TURN_USERNAME` + `TURN_PASSWORD` | the static pair, in `GET /api/v1/app/config` → `calls.ice_servers`, no expiry | a relay that cannot rotate secrets |
| `TURN_URL` + `TURN_SECRET` | `app/config` advertises **`calls.relay_available: true`** and *no* credential; the member fetches a live pair from `/calls/ice-credentials` | production |

With a secret configured, the minted pair is the "TURN REST" shape coturn accepts under
`use-auth-secret`:

```
username   = "<unix-expiry>:user-<id>"
credential = base64(HMAC-SHA1(realm_secret, username))
ttl        = atutu.calls.turn_ttl, clamped to 60..86400 seconds (default 3600)
```

`ice-credentials` returns `{ ice_servers, ice_transport_policy, expires_at, ttl }`, so a client
re-reads it before a long call runs out instead of holding a permanent key. Anonymous readers
never receive a relay entry: `iceServers()` drops it when there is no member to attribute it to.

## Provisioning a relay

`scripts/ops/turn-relay.sh` runs on **the relay host** (it needs a public IP — a NAT'd XAMPP
box cannot be one) and is not executed by anything in the app:

```bash
bash turn-relay.sh --realm relay.example.com --external-ip 203.0.113.10
```

It installs coturn, writes `/etc/turnserver.conf` (backing up any existing file), opens the
3478/5349 listener and the `49160-49200` relay range, restarts the service, and prints the two
`.env` lines to paste into the Atutu server. `turns:` (TLS on 5349) additionally needs a real
certificate for the realm host — a self-signed one is rejected by `RTCPeerConnection`.

Then on the Atutu server:

```bash
ATUTU_CALL_TURN_URL=turn:203.0.113.10:3478,turns:relay.example.com:5349?transport=tcp
ATUTU_CALL_TURN_SECRET=<the secret the script printed>
php artisan config:clear
```

The same two values live under **Admin → Settings → Calls → WebRTC relays** (`turn_secret` is
stored encrypted, `turn_ttl` sets the lifetime). Multiple transports in one comma- or
newline-separated list are intentional: the browser picks whichever survives its firewall.

## Verifying it

Executed on 2026-12-18:

```
php artisan test tests/Feature/CallRelayTest.php     → 11 passed (45 assertions)
php artisan test tests/Feature/CallRingPushTest.php  → 3 passed (23 assertions)

# Mobile/, 2026-12-19
flutter test test/call_relay_test.dart               → 4 passed
flutter test                                         → 401 passed
dart analyze lib/core/config/runtime_config.dart lib/core/network/atutu_api.dart \
  lib/features/calls/presentation/call_controller.dart test/call_relay_test.dart → no issues
node --check public/web/app.js                       → ok
```

`CallRelayTest` asserts the credential equals an independently computed
`base64(hmac_sha1(secret, username))`, the `expires_at` sits one TTL ahead, STUN is offered
before the relay, an anonymous `app/config` reader gets no relay entry, static credentials still
bootstrap without the endpoint, and an unauthenticated request to the endpoint is refused. It also
asserts the *unwrapped* shape the web page parses: `GET /api/calls/ice-credentials` answers
`ice_servers` at the top level (the versionless group carries no envelope), and the `GET
/api/app/config` the page loads on startup carries `calls.relay_available: true`.

The Admin → Settings → Calls path is covered too, because the screen stores the realm secret
encrypted: saving `calls.turn_secret` through `SettingsRepository` and applying
`SettingsConfigurator` must still mint a credential whose HMAC verifies under the plaintext secret,
and a cleared `calls.turn_ttl` (stored as `null`) must fall back to an hour rather than the 60-second
floor.

The shell and PHP implementations were cross-checked directly — both produce
`+qnTv/rHbdkj9KeaFjhdkzzv3uI=` for username `1800000000:user-1` under secret `demo-secret`.

**Not yet proven on this box:** no relay host exists here (no public IP, and neither Docker nor
WSL is installed), so no call has actually carried media through a relay. The test for that is
behavioural: place a call between two different networks and read the call row under
Admin → Calls — `media_path: remote` with `path_source: stats` means a peer reported a relayed
candidate pair ([docs/calls-media-path.md](calls-media-path.md) holds the labelling rules).

## What is still open

1. **No browser or phone on this box has been driven through a real relay.** Both clients are
   wired, but no relay host exists here, so what follows is code-and-shape verification, not a
   completed call.
   - **Web** — `public/web/app.js`: `loadCallRelay()` runs once per call before media is asked for
     (in `beginCall()` and `acceptIncomingCall()`), `callIceServers()`/`callIceTransportPolicy()`
     prefer that minted pair over the `app/config` bootstrap, and `keepCallRelayFresh()` — on the
     existing one-second call ticker — re-mints inside the last two minutes of the credential and
     hands the new pair to each live peer with `RTCPeerConnection.addIceServer()` where the browser
     offers it (feature-detected, so an engine without the method keeps the pair it allocated with
     at setup).
   - **Flutter** — `CallConfig.relayAvailable` is parsed from `relay_available`,
     `AtutuApi.callRelayCredentials()` fetches the pair, and `_createPeerConnection()` awaits
     `_relayIce()` before the peer is built, falling back to the bootstrap list when the platform
     has no relay or the mint fails (a failed mint is retried at most every 30 s per call). A fresh
     pair is taken for every new peer, so a participant who joins an hour into a group call gets a
     valid credential; `flutter_webrtc` exposes no `addIceServer`, so a peer that is already
     connected keeps the allocation it started with. `_teardownMedia()` drops the cached pair.
   With static `ATUTU_CALL_TURN_USERNAME` / `_PASSWORD` credentials both clients keep working off
   `app/config` alone, unchanged. Covered by `Mobile/test/call_relay_test.dart` (4 tests) and
   `tests/Feature/CallRelayTest.php`.
2. **Background ringing needs push, not just the socket.** The ring push now carries
   `channel_id: calls`, `collapse_key: call-<id>`, `notification_priority: max` and a `ttl` equal
   to the ringing timeout, and the app registers FCM tokens at `POST /api/v1/device-tokens` — but
   delivery is a no-op until `PUSH_DRIVER=fcm` and a service-account file are configured
   (`FCM_CREDENTIALS_PATH`). This box runs `PUSH_DRIVER` unset, i.e. the `log` driver, which is
   why `/api/v1/health` reports `services.push: "log"`. Android also needs
   `Mobile/android/app/google-services.json` and a `calls` notification channel before the ring
   can wake a locked screen.
