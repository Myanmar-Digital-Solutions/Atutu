#!/usr/bin/env bash
# Runs the platform gates on this checkout, in the order that fails fastest.
#
# The CI workflow (.github/workflows/ci.yml) is the merge gate; this is the same
# gate one command away from a terminal, which matters because the repository has
# no remote configured and the workflow cannot run itself here.
#
#   scripts/ci/run-all.sh              fast gates (style, schema, API contract)
#   scripts/ci/run-all.sh --full       also the SQLite feature suite
#   scripts/ci/run-all.sh --mysql      also the MariaDB lane (needs a server)
#   scripts/ci/run-all.sh --rebuild    also the migration reproducibility gate
#   scripts/ci/run-all.sh --everything all of the above
#
# Nothing here writes to a live database: the MariaDB and rebuild gates run
# against the scratch schemas named in phpunit.mysql.xml and the script below.
#
# Usage: scripts/ci/run-all.sh [--full] [--mysql] [--rebuild] [--everything]
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

FULL=0 MYSQL_LANE=0 REBUILD=0
for arg in "$@"; do
    case "$arg" in
        --full) FULL=1 ;;
        --mysql) MYSQL_LANE=1 ;;
        --rebuild) REBUILD=1 ;;
        --everything) FULL=1 MYSQL_LANE=1 REBUILD=1 ;;
        -h|--help) sed -n '2,20p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "Unknown option: $arg (try --help)" >&2; exit 2 ;;
    esac
done

PASSED=()
FAILED=()
SKIPPED=()

gate() {
    local name="$1"
    shift
    printf '\n\033[1m▶ %s\033[0m\n' "$name"
    if "$@"; then
        PASSED+=("$name")
        printf '\033[32mPASS\033[0m %s\n' "$name"
    else
        FAILED+=("$name")
        printf '\033[31mFAIL\033[0m %s\n' "$name"
    fi
}

skip() {
    SKIPPED+=("$1")
    printf '\n\033[33mSKIP\033[0m %s — %s\n' "$1" "$2"
}

# --- Backend: the schema must be safe to apply and possible to reproduce ------
gate "Migrations are additive (TD-01)" php scripts/ci/check-destructive-migrations.php

# A migration that already ran is never replayed, so editing one silently forks
# the schema of every database that applied the old text (TD-41).
gate "Applied migrations are not edited (TD-41)" php scripts/ci/check-migration-immutability.php

# --- API: the published contract must match the routes that exist -------------
gate "OpenAPI contract (TD-07)" php artisan test --filter ApiDocsTest

# --- Style: enforced on the paths that are already clean ----------------------
gate "Pint (enforced paths)" vendor/bin/pint --test \
    app/Modules/Shared \
    app/Modules/Security \
    app/Modules/Wallet/Console \
    app/Modules/Suite/Support \
    scripts/ci \
    tests/TestCase.php \
    tests/Feature/ProductionGuardsTest.php \
    tests/Feature/IdentitySafeguardsTest.php \
    tests/Unit/DestructiveMigrationScannerTest.php \
    tests/Unit/MigrationImmutabilityScannerTest.php

if [ "$REBUILD" -eq 1 ]; then
    if command -v mysql >/dev/null 2>&1; then
        gate "Migration reproducibility (TD-37)" bash scripts/ci/verify-migrations.sh
    else
        skip "Migration reproducibility (TD-37)" "the mysql client is not on PATH"
    fi
fi

# --- Web + API together: the Blade desks and the HTTP surface share services --
if [ "$FULL" -eq 1 ]; then
    gate "Feature suite on SQLite" php artisan test
else
    skip "Feature suite on SQLite" "ask for --full (it runs about ten minutes)"
fi

if [ "$MYSQL_LANE" -eq 1 ]; then
    if command -v mysql >/dev/null 2>&1; then
        # Both scratch schemas start empty on purpose: migrate:fresh only resets
        # the default connection, and stale suite tables fail every Feature test.
        gate "Empty the MariaDB scratch schemas" bash scripts/ci/reset-mysql-test-databases.sh
        gate "Feature suite on MariaDB (TD-16)" php artisan test -c phpunit.mysql.xml
    else
        skip "Feature suite on MariaDB (TD-16)" "no local MariaDB/MySQL server on PATH"
    fi
else
    skip "Feature suite on MariaDB (TD-16)" "ask for --mysql"
fi

printf '\n\033[1mGate summary\033[0m\n'
printf '  passed  %s\n' "${#PASSED[@]}"
printf '  failed  %s\n' "${#FAILED[@]}"
printf '  skipped %s\n' "${#SKIPPED[@]}"

if [ "${#FAILED[@]}" -gt 0 ]; then
    printf '\n\033[31mRed gates:\033[0m\n'
    for name in "${FAILED[@]}"; do printf '  · %s\n' "$name"; done
    exit 1
fi

printf '\n\033[32mEvery gate that ran is green.\033[0m\n'
