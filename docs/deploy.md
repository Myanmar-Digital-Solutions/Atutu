# Running the Atutu backend on a server

This is the path from an empty Ubuntu 24.04 (or Debian 12) VPS to an Atutu
deployment that answers `/api/v1/health` with every check green, drains its own
queue, keeps websockets up and survives a reboot.

The kit lives in the repository:

| File | Installs as |
| --- | --- |
| `.env.production.example` | copy to `/var/www/atutu/.env` |
| `scripts/ops/deploy.sh` | run as the deploy user for every release |
| `scripts/ops/deploy/nginx-atutu.conf` | `/etc/nginx/sites-available/atutu` |
| `scripts/ops/deploy/php-fpm-atutu.conf` | `/etc/php/8.4/fpm/pool.d/atutu.conf` |
| `scripts/ops/deploy/atutu-queue.service` | `/etc/systemd/system/` |
| `scripts/ops/deploy/atutu-reverb.service` | `/etc/systemd/system/` |
| `scripts/ops/deploy/atutu-scheduler.{service,timer}` | `/etc/systemd/system/` |
| `scripts/ops/deploy/atutu.logrotate` | `/etc/logrotate.d/atutu` |
| `scripts/ops/backup-database.sh`, `restore-drill.sh` | daily dump and its proof |

Anything that says `atutu.example.com` is a placeholder: replace it with the
real hostname before the first request touches the box.

---

## 1. Target

A single box, no container, nothing else on it:

| Part | Version | Why |
| --- | --- | --- |
| Ubuntu | 24.04 LTS | ships PHP 8.4 in `ondrej` and distro repos |
| PHP | 8.4 FPM | CI pins 8.4 (`.github/workflows/ci.yml`); `composer.json` accepts ^8.3, but 8.3 is measured nowhere |
| Laravel | 12 | `laravel/framework: ^12.0` |
| MariaDB | 10.11 | `DB_CONNECTION=mysql`; two schemas, see step 3 |
| Redis | 7 | queue, cache, session, Reverb scaling |
| Node | 22 | only for `npm run build`; Vite 7 needs ≥ 20.19 |
| nginx | 1.24 | TLS terminator and the public side of Reverb |

2 vCPU / 4 GB / 40 GB is enough to start. The queue worker, Reverb and 10 fpm
children fit inside it; growth is mostly disk (uploads and `storage/logs`).

## 2. Base packages

```bash
add-apt-repository -y ppa:ondrej/php
apt update && apt -y upgrade

apt install -y \
  nginx mariadb-server redis-server \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-curl php8.4-xml php8.4-mbstring \
  php8.4-zip git composer unzip \
  nodejs npm

# certbot's nginx plugin must be installed with it; on Ubuntu 24.04 the distro
# package is a snap and works either way.
snap install --classic certbot || apt install -y certbot python3-certbot-nginx
```

Check the CLI and the FPM runtime separately — an extension present under
`php -v` can still be missing from the fpm `php.ini`, and the web side will
fail while every console command succeeds.

```bash
php -m | grep -i pcntl || echo 'pcntl not loaded'
```

pcntl and zip are the only optional ones: pcntl lets `queue:work` and Reverb
honour SIGTERM instead of being killed mid-job, and zip is used by
`database/seeders/Support/DemoBookEpub.php` when demo books are generated. If
your repository carries `php8.4-pcntl`, install it; if it does not, the
services still run — they just get cut off rather than drained.
**No `php-redis`:** `REDIS_CLIENT=predis`, so Redis is spoken over plain sockets.

Check the runtime the way `deploy.sh` does:

```bash
php -v
php -m | tr 'A-Z' 'a-z' | grep -E '^(ctype|curl|dom|fileinfo|mbstring|openssl|pdo|pdo_mysql|tokenizer|xml)$'
```

Ten lines minimum. `deploy.sh` stops on a missing one, so a partially
provisioned box never gets half a release deployed.

## 3. Database, Redis, deploy user

Atutu keeps two schemas on one server. `DB_BUSINESS_DATABASE` holds the Business
Suite half; the platform half is `DB_DATABASE`. Both need to exist before
`migrate` runs, because 46 migrations build the second one on the `business`
connection and would otherwise land in the wrong place.

```sql
CREATE DATABASE atutu          CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE atutu_business CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'atutu'@'localhost' IDENTIFIED BY 'change-me';
GRANT ALL PRIVILEGES ON atutu.*          TO 'atutu'@'localhost';
GRANT ALL PRIVILEGES ON atutu_business.* TO 'atutu'@'localhost';
FLUSH PRIVILEGES;
```

The collation is what `scripts/ci/verify-migrations.sh` rebuilds against, so
matching it keeps the production schema identical to the CI baseline in
`docs/atutu/schema-baseline/schema.sql` (471 tables: 370 platform, 101 business).

Redis stays on loopback with a password:

```bash
printf 'requirepass %s\n' 'change-me' >> /etc/redis/redis.conf
systemctl restart redis-server
```

Then the user everything runs as. The fpm pool, the queue worker, Reverb and the
scheduler all run as `atutu`, so no process ever writes a file another cannot
read:

```bash
adduser --system --group --home /var/www/atutu --shell /usr/sbin/nologin atutu
usermod -aG www-data atutu
```

## 4. Code and ownership

```bash
git clone <repo-url> /var/www/atutu
chown -R atutu:www-data /var/www/atutu
find /var/www/atutu -type d -exec chmod 775 {} \;
find /var/www/atutu -type f -exec chmod 664 {} \;
```

`storage/` is in `.gitignore`, so the clone arrives with no
`storage/app/private`, `storage/framework/*` or `storage/logs`. `deploy.sh`
creates them before it runs anything that writes; do the same by hand if you
install by rsync.

Set the mode bits first and let the group stay `www-data`: files written later
inherit it because the directories are group-writable (`775`).

## 5. `.env`

```bash
cd /var/www/atutu
cp .env.production.example .env
php artisan key:generate --force
chown atutu:www-data .env && chmod 640 .env
```

Then fill the blanks.

The template carries the ~140 keys whose production value differs from a dev
box's. It is deliberately not the whole list: `.env.example` documents all 450
tunable `ATUTU_*` knobs, and anything this file omits keeps its
`config/atutu.php` default — which is the same value `.env.example` shows
(spot-checked across the money, throttle, upload, cache and map groups). Add a
key when you want to move off a default, then re-run
`php artisan config:cache`.

Four decisions are not obvious from the file:

- **`APP_DEBUG=false`** — `deploy.sh` refuses to run with it true, because a
  debug page leaks env values and query bindings.
- **`TRUSTED_PROXIES=127.0.0.1`** — nginx terminates TLS. Without this, every
  per-IP throttle (OTP request/verify, catalog reads, refresh) counts the whole
  internet as one client, and `ForceHttps` cannot see that the request already
  arrived over https.
- **`ATUTU_BLIND_INDEX_KEY`** — generate once (`openssl rand -hex 32`), store it
  off the box, never rotate it. `bootstrap/` checks it against a real row at
  boot, so a rotated key turns every phone/email lookup into a silent miss.
  `php artisan identity:check-key` proves it; `identity:reindex --dry-run` sizes
  the repair.
- **`REVERB_APP_KEY` / `REVERB_APP_SECRET`** — generate both
  (`openssl rand -hex 20`). They sign broadcasts, so Reverb and the app must
  agree; `deploy.sh` restarts Reverb after every release for exactly this reason.

Four production guards in `app/Providers/AppServiceProvider.php` stop the boot
outright, so they are worth checking before the first restart rather than
discovering through a 500:

| Guard | Refusal message |
| --- | --- |
| mock payment driver | `ATUTU_PAYMENT_DRIVER is still "mock" in production.` |
| fixed OTP code | `ATUTU_OTP_FIXED_CODE is still set in production...` |
| fallback OTP code | `ATUTU_OTP_FALLBACK_CODE is still set in production...` |
| blind index mismatch | key check failure at boot |

Leave `ATUTU_ALLOW_MOCK_PAYMENTS=false` and `ATUTU_ALLOW_FIXED_OTP=false`; both
exist only for a controlled demo. `SMS_DRIVER` matters just as much: `log`
writes the OTP to the log instead of sending it, so phone sign-in cannot finish.

## 6. First install

One pass, in this order. `deploy.sh` automates all of it for later releases;
doing it once by hand is how you see what the script is protecting against.

```bash
su -s /usr/bin/bash atutu          # or: sudo -iu atutu
cd /var/www/atutu
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan storage:link --force
npm install && npm run build       # no package-lock.json yet, so not `npm ci`
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

`npm run build` is required: `public/build` is gitignored, so a server that
skips it serves Blade pages that reference a manifest which does not exist. If
you would rather not keep Node on the production box, build in CI and upload
`public/build/` as an artifact — then pass `--skip-assets` to `deploy.sh`.

Caching config freezes the `.env` values into `bootstrap/cache/config.php`.
That is the point (no per-request parse), and the consequence: **editing `.env`
after this does nothing until `php artisan config:cache` runs again** — which is
why the deploy script re-runs it rather than treating it as setup-only.

## 7. Services

```bash
cp scripts/ops/deploy/nginx-atutu.conf /etc/nginx/sites-available/atutu
sed -i 's/atutu\.example\.com/REAL.HOSTNAME/g' /etc/nginx/sites-available/atutu
ln -s /etc/nginx/sites-available/atutu /etc/nginx/sites-enabled/atutu
rm -f /etc/nginx/sites-enabled/default

cp scripts/ops/deploy/php-fpm-atutu.conf /etc/php/8.4/fpm/pool.d/atutu.conf
mv /etc/php/8.4/fpm/pool.d/www.conf /etc/php/8.4/fpm/pool.d/www.conf.disabled
systemctl restart php8.4-fpm

cp scripts/ops/deploy/atutu-{queue,reverb}.service /etc/systemd/system/
cp scripts/ops/deploy/atutu-scheduler.{service,timer} /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now atutu-queue.service atutu-reverb.service atutu-scheduler.timer

# The A record must already resolve to this box, or the HTTP-01 challenge
# cannot reach /.well-known/acme-challenge/ and certbot gives up.
certbot --nginx -d REAL.HOSTNAME
cp scripts/ops/deploy/atutu.logrotate /etc/logrotate.d/atutu
systemctl reload nginx
```

`deploy.sh` restarts the two daemons, and a non-root user cannot restart
root-owned units. Grant exactly those actions and nothing else:

```bash
cat > /etc/sudoers.d/atutu-deploy <<'EOF'
atutu ALL=(root) NOPASSWD: /usr/bin/systemctl restart atutu-queue.service
atutu ALL=(root) NOPASSWD: /usr/bin/systemctl restart atutu-reverb.service
atutu ALL=(root) NOPASSWD: /usr/bin/systemctl list-timers atutu-scheduler.timer
EOF
chmod 440 /etc/sudoers.d/atutu-deploy
visudo -cf /etc/sudoers.d/atutu-deploy      # must print: parsed OK
```

Without it the deploy still completes — the script warns and skips — but Reverb
keeps running on the previous config and keeps signing broadcasts with the keys
that were cached before this release.

Then prove the three long-running pieces are the ones you think they are:

```bash
systemctl is-active atutu-queue atutu-reverb
systemctl list-timers atutu-scheduler.timer
ss -ltnp | grep 8080          # 127.0.0.1:8080 — never 0.0.0.0
```

Reverb on `0.0.0.0` is the classic mistake: the app then hands clients a `ws://`
socket which an `https://` page cannot open, and every realtime surface fails
while the REST API looks healthy.

## 8. First administrator

The admin console has no seeded login and no hint on the sign-in screen:

```bash
su -s /usr/bin/bash atutu -c 'cd /var/www/atutu && php artisan admin:create ops@example.com'
```

The generated password is printed once. Add `--password=` to set your own.

## 9. Acceptance

`/up` is the framework probe registered in `bootstrap/app.php`: it answers 200
with a small HTML page, which proves nginx → fpm → boot → routing and nothing
about the services. `/api/v1/health` is the gate, because it reports per-check
booleans from `HealthController`: database, cache, queue, storage, broadcast,
sms, push, payments, plus scheduler.

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://REAL.HOSTNAME/up     # 200
curl -s https://REAL.HOSTNAME/api/v1/health | head -c 500
```

Expected: `status: ok` and HTTP 200. Reading a `false`:

- `database` / `cache` — MariaDB or Redis credentials, or the schemas in step 3.
- `queue` — the check calls `Queue::connection()->size()`, so a `false` here is
  Redis unreachable or a `QUEUE_CONNECTION` that disagrees with the unit's
  command line. `sync` always reports true; a sync queue on a server is a
  request-time tax, not a working queue.
- `storage` — the default disk is `local`, rooted at `storage/app/private`, so
  this is a permissions question: the pool user must be able to write and delete
  there. It is not about the `public/storage` symlink.
- `broadcast` — `REVERB_APP_KEY` or `REVERB_APP_SECRET` empty. The check is
  `filled()` on both, so a blank secret in `.env` reads as broken realtime.
- `payments` — mock driver in production, or Wave enabled with any of
  `merchant_id`, `secret`, `frontend_result_url`, `backend_result_url` empty.
- `scheduler` — the timer is not running, or its service failed.
  `health:heartbeat` stamps the cache every minute; two minutes stale degrades
  health by design (`ATUTU_HEALTH_SCHEDULER` defaults to on in production only).

One caveat worth internalising: `sms` and `push` report **configuration shape**,
not delivery. `SMS_DRIVER=log` passes that check while quietly writing OTPs to
`storage/logs` instead of sending them, and `PUSH_DRIVER=log` passes the same
way. A green health response is not proof a member can sign in from a phone —
send a real code to a real number before calling the box live.

In production the response shows the booleans only. Queue depth, `failed_jobs`
count and `scheduler_last_seen_at` appear when an authenticated admin asks
(`diagnosticsVisible()`), which is deliberate, not a bug.

Two end-to-end probes, both as `atutu` in `/var/www/atutu`:

```bash
# 1. the broker answers: a number when Redis is up, a Predis exception when not
php artisan tinker --execute='echo Illuminate\Support\Facades\Queue::connection("redis")->size();'

# 2. the websocket handshake reaches Reverb through the proxy
curl -s -o /dev/null -w '%{http_code}\n' \
  -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
  -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' \
  "https://REAL.HOSTNAME/app/REVERB_APP_KEY?appId=REVERB_APP_ID&origin=https://REAL.HOSTNAME"
```

Probe 1 prints the pending count when Redis answers and throws
`Predis\Connection\ConnectionException` when it does not — checked on a box with
6379 closed. Do not use `queue:work redis --max-time=5` or `queue:monitor redis`
for this: both exit 0 against the same closed port, so they prove the command
parses and nothing else. Nor should you dispatch a closure from
`tinker --execute`: serializable-closure cannot reflect a closure made by
`eval()`, and the command fails before the queue is involved. A real job class
works — `dispatch(new \App\Modules\Integrations\Webhooks\Jobs\DeliverWebhook($id))`
in interactive tinker, then follow `journalctl -u atutu-queue -f` and watch the
job get picked up.

For ordinary operation, drain is watched rather than simulated: `/api/v1/health`
reports `queue_size` to an authenticated admin, and that number should fall back
to zero between bursts.

Probe 2 returns `400` once it reaches Reverb (the handshake params are not
signed), and `502` or `404` when the `/app/` block is wrong — so `400` is the
pass here.

## 10. Backups

```bash
mkdir -p /var/backups/atutu && chown atutu:atutu /var/backups/atutu
su -s /usr/bin/bash atutu -c 'cd /var/www/atutu && bash scripts/ops/backup-database.sh /var/backups/atutu'
bash scripts/ops/restore-drill.sh /var/backups/atutu/atutu-<stamp>.sql.gz
```

Daily, as the deploy user (`crontab -e` as `atutu`):

```cron
15 2 * * * cd /var/www/atutu && bash scripts/ops/backup-database.sh /var/backups/atutu >>/var/log/atutu-backup.log 2>&1
45 2 * * * find /var/backups/atutu -name '*.sql.gz' -mtime +14 -delete
```

The second line is the retention rule: two weeks of dumps, no more, because a
backup directory that fills the disk takes the database down with it.

Copy at least one dump off the box weekly: a backup and a database on the same
disk is a single failure domain.

> **Gap:** `backup-database.sh` dumps `DB_DATABASE` only. The 101 Business Suite
> tables in `atutu_business` are **not** in it, so a restore silently loses the
> suite half. Until that script takes both schemas, back the second one up
> explicitly:
> `MYSQL_PWD=... mysqldump --single-transaction --no-tablespaces atutu_business | gzip > ...`

## 11. Everyday deploys

```bash
cd /var/www/atutu
bash scripts/ops/deploy.sh --dry-run      # see the sequence, change nothing
bash scripts/ops/deploy.sh                # main, full release
bash scripts/ops/deploy.sh --branch=v1.4.0 --skip-assets
```

What it does, in order: preflight (env readable, `APP_DEBUG` false, key present,
PHP ≥ 8.3, required extensions, `migrate:status` connects) → fast-forward the
branch → `artisan down` → `composer install --no-dev` → assets → backup →
`migrate --force` → `storage:link` → config/route/view cache → `queue:restart` →
restart queue and Reverb → `artisan up` → curl `/up` and `/api/v1/health`.

- `artisan up` runs from an `EXIT` trap, so a failed migration cannot leave the
  site behind the 503 page.
- The tree is only ever `git pull --ff-only`. A diverged branch or local commits
  stop the deploy instead of being reset away.
- Root is warned against: it writes root-owned files into `storage/`.
- `--dry-run` prints every command and executes nothing but read-only probes.

## 12. Logs and disk

```bash
journalctl -u atutu-queue -u atutu-reverb --since -1h --no-pager
tail -f /var/www/atutu/storage/logs/laravel.log
df -h /var/www/atutu/storage /var/backups/atutu
```

`storage/logs` rotates daily to 14 copies (step 7); the journald side is capped
with `SystemMaxUse=1G` in `/etc/systemd/journald.conf`. Failed jobs stay in the
`failed_jobs` table and health counts them — replay with
`php artisan queue:retry all` after fixing the cause, not before.

## 13. Rollback

```bash
git checkout <previous-tag>
bash scripts/ops/deploy.sh --skip-git --skip-backup
```

`--skip-backup` only because you already have the dump from before the bad
release. If the bad release ran a migration that added columns, the old code
tolerates them; if it changed data, restore the dump from step 10 — which is
where `restore-drill.sh` earns its keep, so run it on a real dump before you
need it for real.

## 14. Pre-go-live checklist

Run this in CI or on a dev box with a spare MariaDB, not on the production
server: `--everything` adds the MariaDB lane and the scratch-schema rebuild, and
both create and drop databases.

```bash
bash scripts/ci/run-all.sh --everything        # style, schema, contract, both test lanes
```

Run the MariaDB lane, not only the default one: several defects reproduce only
there — `LIKE` on JSON columns returns nothing on MySQL while the SQLite lane
passes, and fixtures keyed on auto-increment ids drift between the two.

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`
- [ ] `php artisan about` shows the values you expect (cached config, not `.env`)
- [ ] both schemas exist, `migrate:status` clean, `verify-migrations.sh` green
- [ ] `TRUSTED_PROXIES`, `SESSION_SECURE_COOKIE=true`, `ATUTU_FORCE_HTTPS=true`
- [ ] `ATUTU_BLIND_INDEX_KEY` set and archived off-box
- [ ] real gateway: `ATUTU_PAYMENT_DRIVER=wave`, `ATUTU_WAVE_ENABLED=true`,
      `ATUTU_ALLOW_MOCK_PAYMENTS=false`; Wave callback URL is public HTTPS on 443
      (self-signed certificates are rejected)
- [ ] `SMS_DRIVER=twilio|firebase` with working credentials; a test number
      receives a real code
- [ ] `PUSH_DRIVER=fcm`, `MAIL_MAILER=smtp`, AI key(s) set
- [ ] `ATUTU_CALL_TURN_URL` filled in — calls between two different networks do
      not connect on STUN alone
- [ ] `CORS_ALLOWED_ORIGINS` listed for every browser client
- [ ] backup cron installed, and the Business Suite gap in step 10 closed
- [ ] `/api/v1/health` returns `status: ok`
- [ ] first admin created, admin sign-in works over https

## 15. Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| `deploy.sh` dies on "APP_KEY is empty or truncated" | key not generated, or `.env` unreadable | `php artisan key:generate --force`; `chmod 640 .env` owned by `atutu` |
| 500 with `ATUTU_PAYMENT_DRIVER is still "mock"` | mock driver refused at boot in production | set a real driver, or `ATUTU_ALLOW_MOCK_PAYMENTS=true` for a demo only |
| Site up, chat/calls dead, no errors | `/app/` proxy missing, or Reverb bound `0.0.0.0` on `ws://` | step 7: proxy block + `ss -ltnp`; keep `REVERB_SCHEME=https` |
| `/api/v1/health` degraded, `scheduler: false` | timer not enabled or failing | `systemctl list-timers`, `journalctl -u atutu-scheduler.service` |
| Jobs pile up, queue check green | worker runs a different connection/queue than the app pushes to | compare `QUEUE_CONNECTION` with the unit's `ExecStart` |
| 429 / throttled sign-ins from many users | proxy not trusted, so one IP = nginx | `TRUSTED_PROXIES=127.0.0.1` then `php artisan config:cache` |
| 502 on every route | fpm socket path vs pool `listen=` mismatch | `/run/php/php8.4-fpm-atutu.sock` in both files |
| 403 `HTTPS is required.` on the API | `ForceHttps` with no `X-Forwarded-Proto` | trust the proxy; terminate TLS at nginx, not at the app |
| `.env` edited, nothing changes | cached config | `php artisan config:cache` (and restart queue/Reverb) |
| `Could not read .env` boot failure | ownership/permissions on `.env` | `chown atutu:www-data .env && chmod 640 .env` |
| Uploaded images 404 | symlink missing | `php artisan storage:link --force` |
| `SQLSTATE[42000] 1140` on a suite list screen | aggregate over an ungrouped column | fix the query, not the mode — see `docs/atutu/` |
| Blank Blade pages after a release | view cache stale | `php artisan view:cache` (deploy.sh does it) |

## 16. What this kit does not cover

- **The XAMPP subfolder trick.** `index.php` and `.htaccess` in the repository
  root exist to run the app from `http://localhost/Atutu/`, the way this
  checkout is served today. On a server the docroot is `public/`, and root must
  stay outside it: with the docroot at the repository root, `.env`, `vendor/`
  and `storage/` are all downloadable by path, which is how a deployed Laravel
  app leaks its database password. The `location ~ /\.(?!well-known)` block is
  the backstop for a misconfigured docroot, not a substitute for the right one.
- **One box only.** No load balancer, no shared session store beyond Redis, no
  Reverb scaling. `REVERB_SCALING_ENABLED` exists in `config/reverb.php`; it
  needs a Redis pub/sub channel and more than one node.
- **No CDNs, no managed DB.** Signed URLs come from the app
  (`ATUTU_*_URL_TTL`); a CDN in front of `/storage/` shortens their useful life.
- **`composer.json` allows PHP ^8.3 while CI pins 8.4** (TD-07). `deploy.sh`
  warns on a non-8.4 runtime rather than stopping, but nothing tests 8.3.
- **No committed npm lockfile**, so asset builds are reproducible only by
  accident. `package-lock.json` should be generated once and committed;
  until then `deploy.sh` runs `npm install`.
- **Secrets stay out of git.** `.env.production.example` has placeholders only;
  `.env` itself is gitignored, and nothing in this kit reads it off the box.
