#!/usr/bin/env bash
# Dumps the configured database to a timestamped gzip file.
# Usage: scripts/ops/backup-database.sh [output-directory]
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
MYSQLDUMP_BIN="${MYSQLDUMP_BIN:-mysqldump}"

OUT_DIR="${1:-$ROOT/storage/backups}"
mkdir -p "$OUT_DIR"

STAMP="$(date +%Y%m%d-%H%M%S)"
FILE="$OUT_DIR/${DB_DATABASE}-${STAMP}.sql.gz"

MYSQL_PWD="$DB_PASSWORD" "$MYSQLDUMP_BIN" \
    --single-transaction --quick --routines --triggers --no-tablespaces \
    --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USERNAME" \
    "$DB_DATABASE" | gzip > "$FILE"

if [ ! -s "$FILE" ]; then
    echo "Backup failed: $FILE is empty" >&2
    exit 1
fi

echo "Backup written: $FILE ($(du -h "$FILE" | cut -f1))"
echo "Verify it with: scripts/ops/restore-drill.sh \"$FILE\""
