#!/usr/bin/env bash
# Empties the two scratch schemas the MariaDB test lane rebuilds.
#
# Both are needed, not just the first. RefreshDatabase runs `migrate:fresh` on
# the default connection, which cannot see the second `business` connection that
# 46 suite migrations write to — leave those tables standing and every business
# migration re-runs into "table already exists", which fails every Feature test
# in the process and makes the database look broken when only the harness is.
#
# Refuses any name that is not a `_test` schema, so a mistyped .env cannot point
# this at a database holding real work.
#
# Usage: scripts/ci/reset-mysql-test-databases.sh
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

DB_HOST="${DB_HOST:-$(env_value DB_HOST 127.0.0.1)}"
DB_PORT="${DB_PORT:-$(env_value DB_PORT 3306)}"
DB_USERNAME="${DB_USERNAME:-$(env_value DB_USERNAME root)}"
DB_PASSWORD="${DB_PASSWORD:-$(env_value DB_PASSWORD '')}"

# The names phpunit.mysql.xml pins, not the .env values a developer works in.
TEST_DATABASE="${TEST_DATABASE:-atutu_test}"
TEST_BUSINESS_DATABASE="${TEST_BUSINESS_DATABASE:-atutu_business_test}"
MYSQL_BIN="${MYSQL_BIN:-mysql}"

mysql_run() {
    MYSQL_PWD="$DB_PASSWORD" "$MYSQL_BIN" \
        --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USERNAME" "$@"
}

for schema in "$TEST_DATABASE" "$TEST_BUSINESS_DATABASE"; do
    case "$schema" in
        *_test) ;;
        *)
            echo "Refusing to touch '$schema': a scratch schema must end in _test." >&2
            exit 1
            ;;
    esac
done

if [ "$TEST_DATABASE" = "$TEST_BUSINESS_DATABASE" ]; then
    echo "Refusing: the platform and suite scratch schemas cannot share one name." >&2
    exit 1
fi

mysql_run -e \
    "DROP DATABASE IF EXISTS \`${TEST_DATABASE}\`;
     DROP DATABASE IF EXISTS \`${TEST_BUSINESS_DATABASE}\`;
     CREATE DATABASE \`${TEST_DATABASE}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
     CREATE DATABASE \`${TEST_BUSINESS_DATABASE}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

leftover="$(mysql_run -N -B -e \
    "SELECT COUNT(*) FROM information_schema.tables
      WHERE table_schema IN ('${TEST_DATABASE}','${TEST_BUSINESS_DATABASE}');")"

if [ "$leftover" != "0" ]; then
    echo "Reset failed: ${leftover} tables survived in the scratch schemas." >&2
    exit 1
fi

echo "Scratch schemas are empty: ${TEST_DATABASE}, ${TEST_BUSINESS_DATABASE}"
