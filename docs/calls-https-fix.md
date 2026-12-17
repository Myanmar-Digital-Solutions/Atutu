# Audio / Video Calls — why they break, and how to run them

**Last verified:** 2026-11-21 on this XAMPP box (`DESKTOP-1LVCN6K`, `192.168.127.157`)
**Stack:** Apache 2.4.65 (80/443) → Laravel 12 + Reverb (0.0.0.0:8080) → web client at `/Atutu/public/web/`

Calls are the only feature in this app that depends on four things outside the
codebase: a secure origin, a websocket reachable on that same origin, a
supervised Reverb process, and (across networks) a TURN relay. All four broke at
once, which is why "the call just never rings" looked like a bug in the call
code. The call code was fine — 18 backend tests already covered a fully
signalled call.

## The four breakages

| # | Broken thing | Symptom | Fix |
| --- | --- | --- | --- |
| 1 | Reverb not running | UI stuck at "Calling…", call row still created in `calls` | `scripts/ops/reverb-service.ps1` (supervised, `-Install` for boot) |
| 2 | Apache `/app/` proxy missing (`mod_proxy_wstunnel` commented out) | `wss://host/app/atutu-key` → Apache 404; https page also can't open `ws://host:8080` (mixed content) | `httpd-proxy.conf` `ProxyPass`, see below |
| 3 | XAMPP's shipped `CN=localhost` cert with no SAN | `https://<LAN IP>` fails outright; every browser rejects it | `scripts/ops/local-dev-tls.sh` (root CA + SAN leaf) |
| 4 | No TURN server | Two devices on different networks never connect, even with 1–3 healthy | `ATUTU_CALL_TURN_*` env / Admin → Settings → Calls |
| 5 | The TLS redirect never reached `/Atutu/public/*` | A phone on `http://<LAN IP>/Atutu/public/web/` stayed on http forever and reported "Calls need a secure connection" | the same rule duplicated into `public/.htaccess`, see below |
| 6 | `Permissions-Policy: camera=()` | Video calls died with `NotAllowedError` on a healthy https page; audio calls worked | `camera=(self)` in `public/.htaccess` and `SecurityHeaders` |

Only `http://localhost` on this one machine could ever place a call before this.

**`2` is the trap.** `ClientConfigController::derivedRealtimeUrl()` deliberately
hands an https page a *port-less* `wss://<host>`, i.e. it assumes the `/app/`
proxy exists. Nothing in the repo created it, and an XAMPP upgrade or a config
edit silently removes it. If calls die with no code change, check the proxy
first.

## Local (this machine)

### Apache

`conf/httpd.conf` — these two must be uncommented:

```apache
LoadModule proxy_http_module modules/mod_proxy_http.so
LoadModule proxy_wstunnel_module modules/mod_proxy_wstunnel.so
```

`conf/extra/httpd-proxy.conf` — included from the global server context so both
vhosts inherit it:

```apache
<IfModule proxy_wstunnel_module>
    ProxyPreserveHost On
    ProxyPass /app/ ws://127.0.0.1:8080/app/ retry=0 timeout=3600
    ProxyPassReverse /app/ ws://127.0.0.1:8080/app/
</IfModule>
```

`conf/extra/httpd-ssl.conf` — the leaf is issued from a local CA, so the chain
has to be served:

```apache
SSLCertificateChainFile "conf/ssl.crt/atutu-ca.crt"
```

Backups of every edited file are kept next to it as `*.bak-atutu-20261121`.
Validate with `httpd -t`, then restart. Note: Apache now runs detached from the
XAMPP Control Panel, so the panel's Stop button will not manage it.

### LAN http is redirected to TLS

`.htaccess` in the repo root sends any private-IP host to TLS before anything
else runs:

```apache
RewriteCond %{HTTPS} !=on
RewriteCond %{HTTP_HOST} ^(?:10\.[\d.]+|172\.(?:1[6-9]|2\d|3[01])\.[\d.]+|192\.168\.[\d.]+)$ [NC]
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=307,L]
```

Browsers only expose `getUserMedia` on a secure origin, so an http:// page on a
LAN address can never start a call, however healthy the rest of the stack is.
307 keeps the method and body, so it is safe for the API and for Reverb
handshakes too. `localhost`/`127.0.0.1` are deliberately excluded — they are
already secure contexts — and a domain host is left alone, so the public box
keeps whatever TLS its own vhost provides. Being a per-directory file, this rule
survives an XAMPP upgrade, unlike the `conf/` edits above. On a LAN box with no
working 443 listener, comment these three lines out there — the redirect is what
makes the address unreachable in that case.

**The rule has to be repeated in `public/.htaccess`.** mod_rewrite applies only
the nearest `.htaccess` that carries rewrite rules, so for a request under
`public/` the root file's rules never run — and `/Atutu/public/web/` is exactly
what a phone opens. The root file alone redirected `/Atutu/`, `/Atutu/web/` and
`/Atutu/api/…` while serving `http://<LAN IP>/Atutu/public/web/` with a plain
200, which is why the jump looked implemented but was not happening on the one
URL that mattered. Both copies are needed; check with

```bash
curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' \
  http://192.168.127.157/Atutu/public/web/          # expect 307 -> https
```

### The camera is a separate gate from the origin

`Permissions-Policy` shipped as `camera=(), microphone=(self)`. An empty
allowlist disables the feature for the top-level page, so even after the page
reached https every video call rejected `getUserMedia` with `NotAllowedError`
while audio calls worked — which is what made this look like an origin problem
for so long. It is now `camera=(self)` in both places that set it
(`public/.htaccess` for static responses, `SecurityHeaders` for Laravel ones);
keep the two identical, since `Header set` only replaces the other when they
match.

For serving setups that do not read `.htaccess` (`php artisan serve --host=…`),
`upgradeToSecureOrigin()` in `public/web/app.js` does the same jump when a call
is attempted, with a one-minute flag so a box with no 443 listener cannot loop.
An incoming call answered from http is not rejected in that case — the page
navigates to https and `resumeIncomingCall()` picks the ringing call back up.

### Certificate

```bash
scripts/ops/local-dev-tls.sh              # autodetects hostname + LAN IPv4
scripts/ops/local-dev-tls.sh 10.0.0.5     # add an extra SAN address
```

It writes `server.crt` / `server.key` / `atutu-ca.crt`, backing up whatever it
replaces as `*.pre-atutu-<stamp>`. Current leaf: `CN=localhost`, SAN
`DNS:localhost, DNS:desktop-1lvcn6k, IP:127.0.0.1, IP:192.168.127.157`,
valid to 2029-02-23.

A CA rather than one self-signed cert because **Android and iOS can only import
a root CA as a trust anchor** — a bare self-signed leaf cannot be trusted on a
phone. Import `atutu-ca.crt`:

```
certutil -addstore -user Root "C:\xampp\apache\conf\ssl.crt\atutu-ca.crt"
```

Re-run the script after a hostname change, an IP change (DHCP), or an XAMPP
upgrade — all three silently restore the broken default cert.

### Reverb

```powershell
powershell -File scripts/ops/reverb-service.ps1            # supervise in this shell
powershell -File scripts/ops/reverb-service.ps1 -Install   # supervised scheduled task at logon
```

The port comes from `.env` (`REVERB_SERVER_PORT`), so what the supervisor runs
and what the API advertises cannot drift apart. Keep it in sync with the
`ProxyPass` port.

### ICE / TURN

`GET /api/app/config` returns `calls.ice_servers` and `calls.ice_transport_policy`.
Defaults live in `.env`; Admin → Settings → Calls overrides them at runtime
without a deploy.

```
ATUTU_CALL_STUN_URLS=stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302
ATUTU_CALL_TURN_URL=            # turn:host:3478,turn:host:5349?transport=tcp
ATUTU_CALL_TURN_USERNAME=
ATUTU_CALL_TURN_PASSWORD=
ATUTU_CALL_FORCE_RELAY=false    # true = iceTransportPolicy:'relay', for diagnostics
```

STUN/TURN values accept commas *or* newlines so a provider's UDP and TCP/TLS
listeners can be offered together and the browser picks whichever survives the
firewall. **`ATUTU_CALL_TURN_URL` is still empty** — LAN calls work, mobile-data
↔ office-wi-fi calls will not until a relay (coturn, OpenRelay, Metered, Xirsys…)
is pointed at it.

## Public box (`atutu.myanmanetwork.com`)

Chosen as the primary target, but this host is not reachable from this
workspace, so these steps are written rather than applied. The certificate is
already valid there, so only the proxy and the process are missing.

**Apache** — add to the port-443 vhost (or the include that the panel generates),
with `proxy_module`, `proxy_http_module` and `proxy_wstunnel_module` loaded:

```apache
ProxyPreserveHost On
ProxyPass /app/ ws://127.0.0.1:8080/app/ retry=0 timeout=3600
ProxyPassReverse /app/ ws://127.0.0.1:8080/app/
```

**Nginx** (if that fronts the box instead) — inside the `server {}` block:

```nginx
location /app/ {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 3600s;
}
```

**Reverb as a service:**

```ini
# /etc/systemd/system/atutu-reverb.service
[Unit]
Description=Atutu Reverb websocket server
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/atutu
ExecStart=/usr/bin/php8.5 artisan reverb:start
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

```bash
systemctl enable --now atutu-reverb
```

Then set the relay env (or use the admin UI), and check:

```bash
curl -s -o /dev/null -w '%{http_code}\n' -H "Upgrade: websocket" -H "Connection: Upgrade" \
  "https://atutu.myanmanetwork.com/app/atutu-key?protocol=7"   # expect 400, not 404
```

`400` = the proxy reached Reverb (bad handshake without real upgrade headers).
`404` from Apache = no proxy. A refused/502 = Reverb is down.

## Verification on 2026-11-21

- `wss://localhost/app/…` and `wss://192.168.127.157/app/…` → `101 Switching Protocols`.
- HTTPS on `localhost`, `127.0.0.1`, the LAN IP and the hostname → 200, cert
  strictly trusted by Windows (no warning).
- Two-account signalling over the real relay: 20/20 — `call.started`,
  `call.answered`, offer/answer with **SDP byte-identical (CRLF preserved)**,
  trickle ICE, `call.ended`.
- Media actually flowed between two peers through the app's own `/api` signalling:
  `iceConnectionState: connected`, one nominated `succeeded` host↔host pair,
  ~40 KB audio each way, `framesSent 9/10`, `framesDecoded 10/9`.
- `php artisan test --filter="Call|ClientConfig|Broadcast"` → 85 passed, 536 assertions.
- Reconnecting clients now re-check for a missed `call.started`
  (`resumeIncomingCall()` in `public/web/app.js`), because Reverb does not
  replay a publish that happened while the socket was down.

## Verified later the same day, after a phone still could not call

- `http://192.168.127.157/Atutu/public/web/` → `307 → https`, and the browser
  lands on `https://192.168.127.157/Atutu/public/web/` with
  `window.isSecureContext === true`. Before the `public/.htaccess` copy it was a
  plain `200` on http.
- `localhost`, `127.0.0.1` and a domain `Host:` still get `200` with no redirect.
- `wss://192.168.127.157/app/atutu-key` → `400` from Reverb through the proxy.
- `Permissions-Policy` now reads `camera=(self), microphone=(self)` on both the
  static shell and a Laravel response.
- `php artisan test --filter="Call|ClientConfig"` → 52 passed.

## Not verified — needs one manual check

**A real camera and microphone.** The automated browser this was tested with
denies `getUserMedia` by policy (`camera: denied`, `mic: denied`) and exposes a
single hidden 0×0 page, so media had to come from a canvas + oscillator. That
proves the transport (capture → `addTrack` → SDP → ICE → DTLS → SRTP → decode)
but not the OS camera prompt. Open `https://localhost/Atutu/public/web/` (or the
LAN IP from a second device) in a normal browser and place one video call and
one audio call.

Two notes for whoever tests next:

- In a hidden/offscreen page `requestAnimationFrame` never fires, so a canvas
  video source sends 0 frames. Use `captureStream(0)` + `track.requestFrame()`
  on a `setInterval`, and expect timers clamped to ~1/s.
- `sw.js` precaches `app.js`; a client fix is invisible until both
  `SHELL_CACHE` and the `app.js?v=` entry are bumped.

## အသုံးပြုရန်

- Web app ကို `https://localhost/Atutu/public/web/` (သို့) `https://192.168.127.157/Atutu/public/web/`
  နဲ့ ဖွင့်ပါ။ LAN IP ကို http နဲ့ ဖွင့်ထားရင်တော့ app က အလိုအလျောက် https ပြောင်းပေးပါမည်။
- Phone / အခြား device သုံးမယ်ဆိုရင် `atutu-ca.crt` ကို CA certificate အဖြစ်
  ထည့်ပြီး Always Trust သတ်မှတ်ရပါမယ်။ Android က http ကို ပိတ်ထားတဲ့အတွက်
  app ကို https origin နဲ့ သုံးပါ။
- ကွန်ရက်ချင်းကူးတဲ့ call (mobile data ↔ wifi) အတွက် TURN server တစ်ခု
  `ATUTU_CALL_TURN_URL` (သို့) Admin → Settings → Calls မှာ ထည့်ရပါမယ်။
