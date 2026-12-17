#!/usr/bin/env bash
# Deploys the Atutu backend on a Linux server: pull, install, migrate, rebuild
# caches, restart the long-running processes, prove the app answers.
#
# Run it as the deploy user from anywhere; the repository root is derived.
#   scripts/ops/deploy.sh                       # main, full deploy
#   scripts/ops/deploy.sh --dry-run             # show the command sequence
#   scripts/ops/deploy.sh --branch=v1.4.0 --skip-assets
#
# Flags:
#   --branch=REF    ref to fast-forward to (default: main)
#   --skip-git      deploy the working tree as it already stands
#   --skip-assets   leave public/build alone (assets shipped another way)
#   --skip-backup   do not dump the database before migrating
#   --no-services   do not restart systemd units (queue, Reverb)
#   --dry-run       print every command instead of running it
#
# The tree is only ever fast-forwarded: a checkout with local commits or a
# branch that has diverged from origin stops here instead of losing work to a
# reset.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="$ROOT/.env"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
BRANCH=main
SKIP_GIT=0
SKIP_ASSETS=0
SKIP_BACKUP=0
NO_SERVICES=0
DRY_RUN=0
MAINTENANCE=0
STARTED_AT="$(date +%s)"

# What the framework reads at boot. event:cache is left out on purpose: every
# listener here is registered in a service provider, and a stale cache would
# hide a listener this release just added.
CACHES=(config route view)

# Laravel 12 floor plus the drivers this deployment talks to. ext-redis is not
# listed because REDIS_CLIENT=predis speaks RESP over plain sockets.
REQUIRED_EXTENSIONS=(ctype curl dom fileinfo mbstring openssl pdo pdo_mysql tokenizer xml)
# pcntl lets queue and Reverb act on SIGTERM; zip is only demo EPUB seeding.
OPTIONAL_EXTENSIONS=(pcntl zip)

for arg in "$@"; do
    case "$arg" in
        --branch=*) BRANCH="${arg#*=}" ;;
        --skip-git) SKIP_GIT=1 ;;
        --skip-assets) SKIP_ASSETS=1 ;;
        --skip-backup) SKIP_BACKUP=1 ;;
        --no-services) NO_SERVICES=1 ;;
        --dry-run) DRY_RUN=1 ;;
        # The leading-comment block *is* the usage text. substr rather than sub
        # here because rewriting $0 in awk would make the next rule see a line
        # that no longer starts with #, and the print would stop after one line.
        -h|--help) awk 'NR>1 { if (!/^#/) exit; line = substr($0, 2); sub(/^ /, "", line); print line }' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "Unknown option: $arg" >&2; exit 2 ;;
    esac
done

say() { printf '\n\033[1;36m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m!!\033[0m %s\n' "$*" >&2; }
die() { printf '\033[1;31mxx\033[0m %s\n' "$*" >&2; exit 1; }

# Print and run, or only print under --dry-run. A failing step always stops the
# deploy, so nothing after it can leave the schema half-migrated.
run() {
    printf '    + %s\n' "$*"
    if [ "$DRY_RUN" -eq 1 ]; then
        return 0
    fi
    "$@"
}

artisan() { run "$PHP_BIN" artisan "$@"; }

# Same reader the other ops scripts use, so .env quoting behaves identically
# here and in backup-database.sh.
env_value() {
    local key="$1" fallback="${2:-}"
    [ -f "$ENV_FILE" ] || { printf '%s' "$fallback"; return; }
    local value
    value="$(grep -E "^${key}=" "$ENV_FILE" | tail -1 | cut -d= -f2- || true)"
    value="${value%\"}"; value="${value#\"}"
    value="${value%\'}"; value="${value#\'}"
    if [ -z "$value" ]; then printf '%s' "$fallback"; else printf '%s' "$value"; fi
}

cd "$ROOT"

# ---------------------------------------------------------------- preflight

say "Preflight"

if [ "$(id -u)" -eq 0 ]; then
    warn "Running as root: files this writes become root-owned and php-fpm"
    warn "then cannot write storage/. Use the deploy user, sudo only for services."
fi

[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing. Copy .env.production.example to .env, fill it, then run php artisan key:generate."
[ -d "$ROOT/vendor" ] || die "vendor/ is missing. Run the first install by hand: composer install --no-dev (docs/deploy.md, step 6)."

APP_ENV="$(env_value APP_ENV local)"
[ "$APP_ENV" = "production" ] || warn "APP_ENV is '$APP_ENV'; production guards in AppServiceProvider stay switched off."
if [ "$(env_value APP_DEBUG false)" = "true" ]; then
    die "APP_DEBUG=true. Refusing to deploy a build that exposes stack traces and env values."
fi

APP_URL="$(env_value APP_URL http://127.0.0.1:8000)"
case "$APP_URL" in
    https://*) : ;;
    *) warn "APP_URL is $APP_URL — an http origin breaks the websocket and payment callbacks." ;;
esac

if [ "$(printf '%s' "$(env_value APP_KEY)" | wc -c)" -le 10 ]; then
    die "APP_KEY is empty or truncated. Run php artisan key:generate --force."
fi

PHP_VERSION="$("$PHP_BIN" -r 'echo PHP_VERSION;' 2>/dev/null || echo 0)"
if ! "$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);'; then
    die "PHP $PHP_VERSION is too old; Laravel 12 needs 8.3 or newer."
fi
[ "$PHP_VERSION" = "${PHP_VERSION#8.4}" ] && warn "PHP $PHP_VERSION: CI measures on 8.4, so this runtime is unexercised elsewhere."

LOADED_MODULES="$("$PHP_BIN" -m 2>/dev/null || true)"

# php -m capitalises some names (PDO, SimpleXML), so compare case-insensitively.
has_extension() { printf '%s\n' "$LOADED_MODULES" | grep -qix -- "$1"; }

for ext in "${REQUIRED_EXTENSIONS[@]}"; do
    has_extension "$ext" || die "PHP extension '$ext' is not loaded. apt install php8.4-$ext"
done
for ext in "${OPTIONAL_EXTENSIONS[@]}"; do
    if ! has_extension "$ext"; then
        if [ "$ext" = pcntl ]; then
            warn "pcntl absent: queue workers and Reverb cannot handle SIGTERM cleanly."
        else
            warn "zip absent: only database/seeders/Support/DemoBookEpub.php needs it."
        fi
    fi
done

# storage/ is gitignored, so a fresh checkout arrives with no directories at
# all. Creating them before anything writes is what makes a first deploy work.
run mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    storage/backups

if [ "$DRY_RUN" -eq 0 ] && [ ! -w storage/logs ]; then
    die "storage/logs is not writable by $(id -un):
   chown -R $(id -un):www-data storage bootstrap/cache
   chmod -R g+ws storage bootstrap/cache"
fi

say "Database reachable"
artisan migrate:status >/dev/null 2>&1 \
    || die "migrate:status failed. Check DB_* in .env and that both schemas exist (docs/deploy.md, step 3)."

# ------------------------------------------------------------------- release

if [ "$SKIP_GIT" -eq 0 ]; then
    say "Release $BRANCH"
    run git fetch --prune --tags origin
    CURRENT="$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo '')"
    if [ -n "$CURRENT" ] && [ "$CURRENT" != "HEAD" ] && [ "$CURRENT" != "$BRANCH" ]; then
        run git checkout "$BRANCH" || die "cannot check out $BRANCH."
    fi
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    + git pull --ff-only origin %s\n' "$BRANCH"
    elif ! git pull --ff-only origin "$BRANCH" >/dev/null; then
        die "$BRANCH has diverged from origin or carries local commits. Resolve that first;
    this script never resets a working tree."
    fi
    HEAD_SHA="$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
    printf '    HEAD %s\n' "$HEAD_SHA"
else
    HEAD_SHA="$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
    say "Working tree as it stands (HEAD $HEAD_SHA)"
fi

# -------------------------------------------------------------- maintenance

say "Maintenance mode"
artisan down --retry=15
MAINTENANCE=1

# Leave maintenance whatever happens between here and the end, so a failed
# migrate cannot strand the site behind the 503 page.
cleanup() {
    local code=$?
    if [ "$MAINTENANCE" -eq 1 ] && [ "$DRY_RUN" -eq 0 ]; then
        MAINTENANCE=0
        "$PHP_BIN" artisan up >/dev/null 2>&1 \
            || warn "artisan up failed; clear it by hand: rm -f storage/framework/down"
    fi
    [ "$code" -eq 0 ] || warn "Deploy stopped (exit $code); the previous release is serving again."
    return "$code"
}
trap cleanup EXIT

# ------------------------------------------------------------------ install

say "Composer (production dependencies)"
run "$COMPOSER_BIN" install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress

if [ "$SKIP_ASSETS" -eq 0 ]; then
    if command -v npm >/dev/null 2>&1; then
        # No package-lock.json is committed, so npm install is the only option
        # here; see docs/deploy.md for building the bundle in CI instead.
        say "Assets"
        run npm install --no-audit --no-fund
        run npm run build
    else
        warn "npm is not installed: resources/css and resources/js stay unbuilt."
        warn "Install Node 22 on this box, or upload public/build from CI."
    fi
else
    say "Assets skipped"
fi

# ------------------------------------------------------------------- schema

if [ "$SKIP_BACKUP" -eq 0 ]; then
    say "Backup before migrating"
    run bash scripts/ops/backup-database.sh storage/backups
    warn "That dump covers DB_DATABASE only; atutu_business is not in it."
    warn "Back up the suite half too (docs/deploy.md, step 10)."
fi

say "Migrate"
artisan migrate --force --no-interaction

# ------------------------------------------------------------- caches, links

say "Storage link"
artisan storage:link --force

for name in "${CACHES[@]}"; do
    say "Cache $name"
    artisan "$name:cache"
done

say "Queue restart signal"
artisan queue:restart

# ------------------------------------------------------------------ services

if [ "$NO_SERVICES" -eq 0 ] && command -v systemctl >/dev/null 2>&1; then
    say "Long-running processes"
    # A deploy user cannot restart units it does not own, so sudo is used unless
    # this is root. The sudoers line that grants exactly these two restarts is
    # in docs/deploy.md, step 7.
    SUDO=''
    [ "$(id -u)" -ne 0 ] && command -v sudo >/dev/null 2>&1 && SUDO='sudo'
    # queue:restart above lets a worker finish its current job, so restarting it
    # here is a formality. Reverb has no restart signal and must cycle to pick
    # up the cached config and its signing keys.
    for unit in atutu-queue.service atutu-reverb.service; do
        if [ "$DRY_RUN" -eq 1 ] || systemctl list-unit-files "$unit" >/dev/null 2>&1; then
            run $SUDO systemctl restart "$unit"
        else
            warn "$unit is not installed; see docs/deploy.md, step 7."
        fi
    done
    say "Scheduler timer (should be active, next run within a minute)"
    if [ "$DRY_RUN" -eq 1 ] || systemctl list-unit-files atutu-scheduler.timer >/dev/null 2>&1; then
        run $SUDO systemctl list-timers --no-pager atutu-scheduler.timer
    else
        warn "atutu-scheduler.timer is not installed; /api/v1/health will report
    scheduler: false within two minutes of this deploy."
    fi
else
    warn "Skipped service restarts. A Reverb process still running on the old"
    warn "config keeps signing broadcasts with the previous keys."
fi

# ---------------------------------------------------------------------- smoke

say "Health"
if [ "$DRY_RUN" -eq 0 ]; then
    for path in /up /api/v1/health; do
        status="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "${APP_URL%/}${path}" || echo 000)"
        case "$status" in
            200) printf '    ok   %-16s %s\n' "$path" "$status" ;;
            503) printf '    fail %-16s %s (degraded: read the checks object)\n' "$path" "$status" ;;
            000) warn "$path did not answer at ${APP_URL%}" ;;
            *) warn "$path answered $status" ;;
        esac
    done
    run "$PHP_BIN" artisan about --only=environment
else
    printf '    + curl %s/up and %s/api/v1/health\n' "${APP_URL%/}" "${APP_URL%/}"
fi

say "Done in $(( $(date +%s) - STARTED_AT ))s (HEAD $HEAD_SHA)"
