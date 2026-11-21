#!/usr/bin/env bash
# Restores a backup into a throwaway database and checks it is usable.
# The production database is never touched.
#
# Usage: scripts/ops/restore-drill.sh <backup.sql.gz> [--keep]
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

if [ $# -lt 1 ]; then
    echo "Usage: $0 <backup.sql.gz> [--keep]" >&2
    exit 1
fi

BACKUP="$1"
KEEP="${2:-}"

if [ ! -f "$BACKUP" ]; then
    echo "Backup not found: $BACKUP" >&2
    exit 1
fi

DB_HOST="$(env_value DB_HOST 127.0.0.1)"
DB_PORT="$(env_value DB_PORT 3306)"
DB_USERNAME="$(env_value DB_USERNAME root)"
DB_PASSWORD="$(env_value DB_PASSWORD '')"
DB_DATABASE="$(env_value DB_DATABASE atutu)"
MYSQL_BIN="${MYSQL_BIN:-mysql}"

STAMP="$(date +%Y%m%d%H%M%S)"
DRILL_DB="${DB_DATABASE}_restore_drill_${STAMP}"

mysql_run() {
    MYSQL_PWD="$DB_PASSWORD" "$MYSQL_BIN" \
        --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USERNAME" "$@"
}

cleanup() {
    if [ "$KEEP" != "--keep" ]; then
        mysql_run -e "DROP DATABASE IF EXISTS \`$DRILL_DB\`;" || true
        echo "Dropped drill database $DRILL_DB"
    else
        echo "Kept drill database $DRILL_DB"
    fi
}
trap cleanup EXIT

mysql_run -e "CREATE DATABASE \`$DRILL_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
echo "Created $DRILL_DB"

gunzip -c "$BACKUP" | mysql_run "$DRILL_DB"
echo "Restored $BACKUP"

TABLES="$(mysql_run -N -B "$DRILL_DB" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$DRILL_DB';")"
USERS="$(mysql_run -N -B "$DRILL_DB" -e "SELECT COUNT(*) FROM users;")"
LEDGER_SUM="$(mysql_run -N -B "$DRILL_DB" -e "SELECT COALESCE(SUM(balance), 0) FROM wallets;")"

echo "tables=$TABLES users=$USERS ledger_sum=$LEDGER_SUM"

if [ "$TABLES" -lt 100 ]; then
    echo "Restore drill FAILED: only $TABLES tables restored" >&2
    exit 1
fi

if [ "$LEDGER_SUM" != "0" ]; then
    echo "Restore drill FAILED: wallet balances do not net to zero" >&2
    exit 1
fi

echo "Restore drill PASSED"
