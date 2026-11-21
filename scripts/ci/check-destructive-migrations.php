#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__.'/DestructiveMigrationScanner.php';

$root = dirname(__DIR__, 2);
$migrations = glob($root.'/database/migrations/*.php') ?: [];

/**
 * Pre-Phase-1 migrations that already broke the additive-only rule.
 * They are never edited; their impact is compensated by later migrations.
 */
$allowlist = [
    '2026_11_30_000003_create_business_vendor_table.php' => 'Phase 0 finding TD-01; compensated by 2026_12_09_000001_restore_vendors_business_id.php',
    '2026_11_21_000001_align_moments_with_wechat.php' => 'Pre-Phase-1: backfilled moment_media before dropping legacy columns',
];

$failures = [];
$notices = [];

foreach ($migrations as $path) {
    $file = basename($path);
    $source = (string) file_get_contents($path);
    $constraints = DestructiveMigrationScanner::constraintChanges($source);

    if ($constraints !== []) {
        $notices[$file] = $constraints;
    }

    $violations = DestructiveMigrationScanner::violations($source);

    if ($violations === []) {
        continue;
    }

    if (isset($allowlist[$file])) {
        fwrite(STDOUT, "allowed: {$file} (".implode(', ', $violations).") — {$allowlist[$file]}\n");

        continue;
    }

    $failures[$file] = $violations;
}

foreach ($notices as $file => $constraints) {
    fwrite(STDOUT, "notice: {$file} adjusts ".implode(', ', $constraints)." (no rows removed)\n");
}

foreach ($failures as $file => $violations) {
    fwrite(STDERR, "FAIL {$file}: up() performs ".implode(', ', $violations)."\n");
}

if ($failures !== []) {
    fwrite(STDERR, "\nMigrations must be additive. Move destructive work into an approved, backed-up plan.\n");
    exit(1);
}

fwrite(STDOUT, 'OK: '.count($migrations)." migrations scanned, no unapproved destructive up() operations.\n");
exit(0);
