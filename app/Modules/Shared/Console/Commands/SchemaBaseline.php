<?php

namespace App\Modules\Shared\Console\Commands;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Writes a normalized DDL snapshot of the current database so schema drift
 * can be reviewed in code review instead of discovered in production.
 *
 * The committed baseline describes what the migrations reproduce, and
 * `scripts/ci/verify-migrations.sh` compares it against a scratch rebuild — so
 * regenerate from a database with no pending migrations, or the file records
 * the un-migrated shape and the next rebuild fails the check.
 *
 * Both connections are dumped. Twenty-one suite tables (`accounting_*`,
 * `crm_*`, `desk_*`, `help_*`, `webhook_deliveries`) are created on the second
 * `business` connection, and a snapshot of the default one alone loses them —
 * which reads as drift on every rebuild and quietly retired the gate. A table
 * is recorded under the connection that owns it, ordered by name, so a checkout
 * where both halves share one schema and one where they are split write the
 * same file.
 */
class SchemaBaseline extends Command
{
    protected $signature = 'schema:baseline
        {--output=docs/atutu/schema-baseline/schema.sql : File to write}
        {--check : Compare against the file instead of writing it}';

    protected $description = 'Dump a normalized schema baseline for both connections, or verify the database matches it';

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
        return $this->defaultConnection()->getDriverName() === 'sqlite'
            ? $this->dumpSqlite()
            : $this->dumpMysql();
    }

    /**
     * Every connection holding a table, deduplicated when both halves resolve
     * to the same schema so an unsplit checkout is not dumped twice.
     *
     * @return array<string, ConnectionInterface>
     */
    private function connections(): array
    {
        $default = (string) config('database.default');
        $names = array_values(array_unique([$default, BusinessSchema::CONNECTION]));

        $seen = [];
        $connections = [];

        foreach ($names as $name) {
            $connection = DB::connection($name);
            $identity = $connection->getDriverName().'|'.(string) $connection->getDatabaseName();

            if (isset($seen[$identity])) {
                continue;
            }

            $seen[$identity] = true;
            $connections[$name] = $connection;
        }

        return $connections;
    }

    private function defaultConnection(): ConnectionInterface
    {
        return DB::connection((string) config('database.default'));
    }

    private function dumpMysql(): string
    {
        $output = $this->header();

        foreach ($this->tables() as $entry) {
            $row = DB::connection($entry['connection'])
                ->selectOne('SHOW CREATE TABLE `'.str_replace('`', '``', $entry['table']).'`');
            $values = array_values((array) $row);
            $create = (string) end($values);

            $output .= $this->tableHeader($entry).$this->normalize($create).";\n\n";
        }

        return $output;
    }

    private function dumpSqlite(): string
    {
        $output = $this->header();

        $entries = [];

        foreach ($this->connections() as $connection => $instance) {
            $rows = $instance->select(
                "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
            );

            foreach ($rows as $row) {
                if (! is_string($row->sql) || $row->sql === '') {
                    continue;
                }

                $entries[] = ['connection' => $connection, 'table' => (string) $row->name, 'sql' => $row->sql];
            }
        }

        foreach ($this->ordered($entries) as $entry) {
            $output .= $this->tableHeader($entry).$this->normalize($entry['sql']).";\n\n";
        }

        return $output;
    }

    /**
     * The tables of every connection, each tagged with the connection holding
     * it and sorted by name so the file does not depend on connection order.
     *
     * @return list<array{connection: string, table: string}>
     */
    private function tables(): array
    {
        $entries = [];

        foreach ($this->connections() as $connection => $instance) {
            $rows = $instance->select('SHOW TABLES');

            foreach ($rows as $row) {
                $entries[] = ['connection' => $connection, 'table' => (string) array_values((array) $row)[0]];
            }
        }

        return $this->ordered($entries);
    }

    /**
     * @param  list<array{connection: string, table: string}>  $entries
     * @return list<array{connection: string, table: string}>
     */
    private function ordered(array $entries): array
    {
        usort($entries, fn (array $a, array $b): int => [$a['table'], $a['connection']] <=> [$b['table'], $b['connection']]);

        return array_values($entries);
    }

    private function header(): string
    {
        $default = $this->defaultConnection();
        $database = (string) $default->getDatabaseName();

        return "-- ATUTU schema baseline\n-- database: {$database}\n\n";
    }

    /**
     * @param  array{connection: string, table: string}  $entry
     */
    private function tableHeader(array $entry): string
    {
        return '-- table: '.$entry['table']."\n".'-- connection: '.$entry['connection']."\n";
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

        // Which connection a table sits on is where it is created, not how it is
        // shaped: the same migrations must reproduce the same baseline whether or
        // not this checkout has run business:split.
        $sql = preg_replace('/^-- connection: .*\n?/m', '', $sql) ?? $sql;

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
