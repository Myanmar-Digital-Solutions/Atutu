<?php

namespace App\Modules\Shared\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Writes a normalized DDL snapshot of the current database so schema drift
 * can be reviewed in code review instead of discovered in production.
 *
 * The committed baseline describes what the migrations reproduce, and
 * `scripts/ci/verify-migrations.sh` compares it against a scratch rebuild — so
 * regenerate from a database with no pending migrations, or the file records
 * the un-migrated shape and the next rebuild fails the check.
 */
class SchemaBaseline extends Command
{
    protected $signature = 'schema:baseline
        {--output=docs/atutu/schema-baseline/schema.sql : File to write}
        {--check : Compare against the file instead of writing it}';

    protected $description = 'Dump a normalized schema baseline, or verify the database matches it';

    public function handle(): int
    {
        $dump = $this->dump();
        $path = base_path((string) $this->option('output'));

        if ((bool) $this->option('check')) {
            if (! is_file($path)) {
                $this->error('No baseline at '.$path.'. Run schema:baseline first.');

                return self::FAILURE;
            }

            $baseline = (string) file_get_contents($path);

            if ($this->normalize($baseline) === $this->normalize($dump)) {
                $this->info('Schema matches the committed baseline.');

                return self::SUCCESS;
            }

            $this->error('Schema drift detected against '.$path);

            return self::FAILURE;
        }

        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->error('Unable to create '.$directory);

            return self::FAILURE;
        }

        file_put_contents($path, $dump);

        $this->info('Wrote '.substr_count($dump, 'CREATE TABLE').' tables to '.$path);

        return self::SUCCESS;
    }

    private function dump(): string
    {
        $driver = DB::connection()->getDriverName();

        return $driver === 'sqlite' ? $this->dumpSqlite() : $this->dumpMysql();
    }

    private function dumpMysql(): string
    {
        $database = DB::getDatabaseName();
        $output = "-- ATUTU schema baseline\n-- database: {$database}\n\n";

        $tables = collect(DB::select('SHOW TABLES'))
            ->map(fn ($row): string => (string) array_values((array) $row)[0])
            ->sort()
            ->values();

        foreach ($tables as $table) {
            $row = DB::selectOne('SHOW CREATE TABLE `'.str_replace('`', '``', $table).'`');
            $values = array_values((array) $row);
            $create = (string) end($values);

            $output .= '-- table: '.$table."\n".$this->normalize($create).";\n\n";
        }

        return $output;
    }

    private function dumpSqlite(): string
    {
        $output = "-- ATUTU schema baseline\n-- database: sqlite\n\n";

        $rows = DB::select(
            "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );

        foreach ($rows as $row) {
            if (! is_string($row->sql) || $row->sql === '') {
                continue;
            }

            $output .= '-- table: '.$row->name."\n".$this->normalize($row->sql).";\n\n";
        }

        return $output;
    }

    /**
     * Strip volatile values so the same migrations produce the same text.
     *
     * MariaDB lists table indexes in creation order, which differs between a
     * fresh rebuild and a table altered later. Index lines are sorted so the
     * comparison reflects structure, not history.
     */
    private function normalize(string $sql): string
    {
        $sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql) ?? $sql;
        $sql = preg_replace('/\r\n?/', "\n", $sql) ?? $sql;
        $sql = preg_replace('/^-- database: .*\n?/m', '', $sql) ?? $sql;

        $output = [];
        $block = [];
        $inTable = false;

        foreach (explode("\n", $sql) as $line) {
            if (! $inTable && preg_match('/^CREATE TABLE /', $line) === 1) {
                $inTable = true;
                $block = [$line];

                continue;
            }

            if ($inTable) {
                $block[] = $line;

                if (preg_match('/^\)/', $line) === 1) {
                    $output = array_merge($output, $this->canonicalTable($block));
                    $block = [];
                    $inTable = false;
                }

                continue;
            }

            $output[] = rtrim($line);
        }

        if ($block !== []) {
            $output = array_merge($output, $this->canonicalTable($block));
        }

        return rtrim(implode("\n", $output));
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function canonicalTable(array $lines): array
    {
        $indexLines = [];
        $other = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s+(UNIQUE KEY|PRIMARY KEY|CONSTRAINT|INDEX|KEY)\b/', $line) === 1) {
                $indexLines[] = rtrim(rtrim($line), ',');

                continue;
            }

            $other[] = rtrim($line);
        }

        if ($indexLines === []) {
            return $other;
        }

        sort($indexLines);

        $closing = array_pop($other);

        $last = count($other) - 1;
        if ($last >= 0) {
            $other[$last] = rtrim($other[$last], ',').',';
        }

        // MariaDB only omits the comma on whichever definition it emitted last,
        // so commas must be rebuilt after reordering.
        $body = [];
        $count = count($indexLines);
        foreach ($indexLines as $position => $line) {
            $body[] = $position === $count - 1 ? $line : $line.',';
        }

        return array_merge($other, $body, [$closing]);
    }
}
