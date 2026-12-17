#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__.'/MigrationImmutabilityScanner.php';

/**
 * Usage:
 *   scripts/ci/check-migration-immutability.php            gate: fail on an edited applied migration
 *   scripts/ci/check-migration-immutability.php --record   accept the tree as the new baseline
 *
 * --record is the escape hatch, and it is deliberately visible: it rewrites a
 * committed file, so a reviewer sees the schema-history decision instead of a
 * silent divergence between the databases and database/migrations.
 */
$root = dirname(__DIR__, 2);
$manifestPath = $root.'/docs/atutu/schema-baseline/applied-migrations.json';
$record = in_array('--record', $argv, true);

$current = [];

foreach (glob($root.'/database/migrations/*.php') ?: [] as $path) {
    $current[basename($path)] = MigrationImmutabilityScanner::fingerprint((string) file_get_contents($path));
}

ksort($current);

if ($record) {
    $payload = [
        'recorded_at' => date('Y-m-d'),
        'note' => 'Fingerprints of database/migrations as accepted by the schema owner. '
            .'Editing a listed file is a divergence: migrations already run there are never replayed.',
        'migrations' => $current,
    ];

    if (! is_dir(dirname($manifestPath))) {
        mkdir(dirname($manifestPath), 0o755, true);
    }

    file_put_contents(
        $manifestPath,
        json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
    );

    fwrite(STDOUT, 'Recorded '.count($current).' migrations into '.basename($manifestPath).".\n");
    exit(0);
}

if (! is_file($manifestPath)) {
    fwrite(STDERR, "FAIL: no recorded baseline at docs/atutu/schema-baseline/applied-migrations.json.\n"
        ."Create one with: php scripts/ci/check-migration-immutability.php --record\n");

    exit(1);
}

$payload = json_decode((string) file_get_contents($manifestPath), true);
$recorded = is_array($payload['migrations'] ?? null) ? $payload['migrations'] : [];

$diff = MigrationImmutabilityScanner::compare($recorded, $current);

if ($diff['changed'] !== []) {
    fwrite(STDERR, "\nThese migrations are already recorded as applied, so no database will replay them:\n");

    foreach ($diff['changed'] as $file) {
        fwrite(STDERR, "  EDITED  {$file}\n");
    }

    fwrite(STDERR, "\nAdd a new migration that performs the change instead. If the edit really is the\n"
        ."schema-history decision, accept it with --record and say why in the commit.\n");
}

if ($diff['removed'] !== []) {
    fwrite(STDERR, "\nRecorded migrations missing from database/migrations:\n");

    foreach ($diff['removed'] as $file) {
        fwrite(STDERR, "  DELETED {$file}\n");
    }

    fwrite(STDERR, "\nAn applied file that disappears leaves the ledger pointing at nothing.\n");
}

if ($diff['changed'] !== [] || $diff['removed'] !== []) {
    exit(1);
}

fwrite(STDOUT, sprintf(
    $diff['added'] === []
        ? "OK: %d migrations, none edited or added since the recorded baseline.\n"
        : "OK: %d migrations, %d added since the recorded baseline, none edited after applying.\n",
    count($current),
    count($diff['added']),
));
exit(0);
