#!/usr/bin/env bash
# Rebuilds the schema from migrations in a scratch database and compares it
# with the committed baseline. Fails on any drift.
#
# Two schemas are rebuilt, never one: the platform half lives on the default
# connection and 46 migrations build the suite half on the second `business`
# connection. A migration run follows both, so pinning only the first would
# replay the suite migrations into the live workspace schema. The run records
# the platform half; the suite half has no baseline yet.
#
# Usage: scripts/ci/verify-migrations.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="$ROOT/.env"

env_value() {
    local key="$1" fallback="${2:-}"
    if [ ! -f "$ENV_FILE" ]; then
        printf '%s' "$fallback"
        return
    fi
    local value
    value="$(grep -E "^${key}=" "$ENV_FILE" | tail -1 | cut -d= -f2- || true)"
    value="${value%\"}"; value="${value#\"}"
    value="${value%\'}"; value="${value#\'}"
    if [ -z "$value" ]; then printf '%s' "$fallback"; else printf '%s' "$value"; fi
}

DB_HOST="$(env_value DB_HOST 127.0.0.1)"
DB_PORT="$(env_value DB_PORT 3306)"
DB_USERNAME="$(env_value DB_USERNAME root)"
DB_PASSWORD="$(env_value DB_PASSWORD '')"
DB_DATABASE="$(env_value DB_DATABASE atutu)"
BUSINESS_DATABASE="$(env_value DB_BUSINESS_DATABASE "$DB_DATABASE")"
MYSQL_BIN="${MYSQL_BIN:-mysql}"

SCRATCH="${DB_DATABASE}_schema_verify"
SCRATCH_BUSINESS="${BUSINESS_DATABASE}_schema_verify"

mysql_run() {
    MYSQL_PWD="$DB_PASSWORD" "$MYSQL_BIN" \
        --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USERNAME" "$@"
}

cleanup() {
    mysql_run -e "DROP DATABASE IF EXISTS \`$SCRATCH\`; DROP DATABASE IF EXISTS \`$SCRATCH_BUSINESS\`;" || true
}
trap cleanup EXIT

if [ ! -f "$ROOT/docs/atutu/schema-baseline/schema.sql" ]; then
    echo "Missing docs/atutu/schema-baseline/schema.sql. Run: php artisan schema:baseline" >&2
    exit 1
fi

mysql_run -e "DROP DATABASE IF EXISTS \`$SCRATCH\`; CREATE DATABASE \`$SCRATCH\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# A checkout without DB_BUSINESS_DATABASE keeps both halves in one schema, so
# the second scratch is only built when the two names differ.
if [ "$SCRATCH_BUSINESS" != "$SCRATCH" ]; then
    mysql_run -e "DROP DATABASE IF EXISTS \`$SCRATCH_BUSINESS\`; CREATE DATABASE \`$SCRATCH_BUSINESS\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
fi

cd "$ROOT"
DB_DATABASE="$SCRATCH" DB_BUSINESS_DATABASE="$SCRATCH_BUSINESS" php artisan migrate --force --no-interaction

if DB_DATABASE="$SCRATCH" DB_BUSINESS_DATABASE="$SCRATCH_BUSINESS" php artisan schema:baseline --check; then
    echo "Migration reproducibility PASSED"
else
    echo "Migration reproducibility FAILED: rebuilt schema differs from the baseline" >&2
    echo "If the difference is intended, regenerate: php artisan schema:baseline" >&2
    exit 1
fi
