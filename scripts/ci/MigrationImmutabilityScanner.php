<?php

/**
 * Compares a recorded fingerprint of every migration file against the file as it
 * stands now, so an edit to a migration that has already run somewhere is caught
 * in review instead of surfacing months later as a schema that no longer matches
 * the code that built it.
 *
 * The reason this needs a gate of its own: `migrations` records only the file
 * *name*, so a changed file re-reads as applied and `migrate` never replays it.
 * On 2026-11-23 that left the live `award_votes` table with a single-column
 * `award_votes_idempotency_unique` while `2027_03_09_000002` had long since
 * declared `(user_id, idempotency_key)`, and 62 other indexes carried the names a
 * fresh rebuild never produces.
 *
 * The fingerprint ignores indentation, line endings and whole-line comments,
 * because a Pint reformat of an applied migration is not a schema change. A
 * comment that trails code is hashed with it, which is the conservative direction:
 * it fails loudly and `--record` clears it. Any edit that alters a statement
 * changes the fingerprint.
 */
final class MigrationImmutabilityScanner
{
    /**
     * @param  array<string,string>  $recorded  file name => fingerprint at the last accepted baseline
     * @param  array<string,string>  $current  file name => fingerprint on disk
     * @return array{changed: list<string>, added: list<string>, removed: list<string>}
     */
    public static function compare(array $recorded, array $current): array
    {
        $changed = [];
        $removed = [];

        foreach ($recorded as $file => $fingerprint) {
            if (! array_key_exists($file, $current)) {
                $removed[] = $file;
            } elseif ($current[$file] !== $fingerprint) {
                $changed[] = $file;
            }
        }

        $added = array_values(array_diff(array_keys($current), array_keys($recorded)));
        sort($changed);
        sort($removed);
        sort($added);

        return ['changed' => $changed, 'added' => $added, 'removed' => $removed];
    }

    /**
     * A hash of the migration's statements, insensitive to formatting only.
     */
    public static function fingerprint(string $source): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $source);
        $lines = [];

        foreach (explode("\n", $normalized) as $line) {
            $trimmed = ltrim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '//')
                || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '/*')
                || str_starts_with($trimmed, '*')) {
                continue;
            }

            $lines[] = $trimmed;
        }

        $code = preg_replace('/\s+/', ' ', implode(' ', $lines)) ?? '';

        return hash('sha256', trim($code));
    }
}
