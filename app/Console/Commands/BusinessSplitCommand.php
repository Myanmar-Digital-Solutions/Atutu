<?php

namespace App\Console\Commands;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Moves the workspace tables that a single-schema checkout already has onto the
 * business schema.
 *
 * `BusinessSchema` routes the tenant tables to the `business` connection and its
 * connector creates `atutu_business` on first connect, but a checkout that ran its
 * migrations before `DB_BUSINESS_DATABASE` was set has those tables — and their
 * rows — only in the platform schema. The migration records say `Ran`, so
 * `php artisan migrate` never revisits them and every tenant read dies with
 * "Base table or view not found". This is the one step migrations cannot take for
 * themselves: rebuild each inventory table on the business side, carry its rows
 * over, and only drop the platform copy once the copy is proven.
 *
 * Structure comes from `CREATE TABLE ... LIKE`, which copies columns, indexes and
 * primary keys but not foreign keys. The intra-schema ones are declared again
 * afterwards; the ones pointing across the line are not, because past the boundary
 * `workspace_id`, `user_id` and friends are plain indexed columns and integrity is
 * the application's job. A checkout that starts split needs none of this — with
 * `DB_BUSINESS_DATABASE` set before the first `migrate`, the migrations build both
 * halves directly.
 *
 * The destructive half runs last and only after every moved table's row count
 * matches, so an interrupted run leaves the platform schema intact and can simply
 * be re-run. `--keep-source` stops before the drop for an operator who wants to
 * watch both halves for a while; a later run without it finishes the job.
 */
class BusinessSplitCommand extends Command
{
    protected $signature = 'business:split
        {--dry-run : Report the move without writing to either schema}
        {--keep-source : Copy onto the business schema and leave the platform tables in place}';

    protected $description = 'Move the Business Suite tenant tables onto the business schema';

    public function handle(): int
    {
        $platform = (string) config('database.default');
        $business = BusinessSchema::CONNECTION;
        $platformDb = BusinessSchema::databaseName($platform);
        $businessDb = BusinessSchema::databaseName($business);

        if ($platformDb === null || $businessDb === null || $platformDb === $businessDb) {
            $this->error('The business connection resolves to the platform schema, so there is nothing to split.');
            $this->line('Set <info>DB_BUSINESS_DATABASE</info> for a split schema, or run <info>php artisan migrate</info> to build both halves directly.');

            return self::FAILURE;
        }

        foreach ([$platform => $platformDb, $business => $businessDb] as $name => $database) {
            $driver = (string) config("database.connections.{$name}.driver");

            if (! in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->error("business:split moves tables between schemas on one MySQL server; the [{$name}] connection is [{$driver}].");
                $this->line('Build the split schema by running <info>php artisan migrate</info> with <info>DB_BUSINESS_DATABASE</info> set.');

                return self::FAILURE;
            }

            if (! $this->isIdentifier($database)) {
                $this->error("The [{$name}] database name [{$database}] is not a usable identifier.");

                return self::FAILURE;
            }
        }

        $inventory = array_values(array_filter(BusinessSchema::TABLES, fn (string $table): bool => $this->isIdentifier($table)));
        $onPlatform = $this->tablesIn($platformDb, $inventory);
        $onBusiness = $this->tablesIn($businessDb, $inventory);

        $toCreate = array_values(array_intersect($onPlatform, array_diff($inventory, $onBusiness)));
        $onBoth = array_values(array_intersect($onPlatform, $onBusiness));
        $onBusinessOnly = array_values(array_diff($onBusiness, $onPlatform));
        $notCreated = array_values(array_diff($inventory, $onPlatform, $onBusiness));

        $keys = $this->foreignKeys($platformDb);
        $businessSide = array_flip(array_merge($toCreate, $onBusiness));
        $dropSet = $this->option('keep-source') ? [] : array_merge($toCreate, $onBoth);

        $declare = array_values(array_filter(
            $keys,
            fn (array $fk): bool => isset($businessSide[$fk['child']], $businessSide[$fk['parent']]),
        ));
        $acrossLine = array_values(array_filter(
            $keys,
            fn (array $fk): bool => isset($businessSide[$fk['child']]) && ! isset($businessSide[$fk['parent']]),
        ));
        $blocking = array_values(array_filter(
            $keys,
            fn (array $fk): bool => in_array($fk['parent'], $dropSet, true) && ! in_array($fk['child'], $dropSet, true),
        ));

        $this->info("Splitting {$platformDb} → {$businessDb} (".count($inventory).' inventory tables)');
        $this->line('  create: '.count($toCreate).' tables');
        $this->line('  already on both sides: '.count($onBoth).' tables');
        $this->line('  already on the business schema: '.count($onBusinessOnly).' tables');
        $this->line('  re-declare foreign keys: '.count($declare));
        $this->line('  drop instead of carry (points across the boundary): '.count($acrossLine));
        $this->line('  drop platform copy: '.count($dropSet).' tables');

        if ($notCreated !== []) {
            $this->line('  <comment>not created on either schema, run php artisan migrate:</comment> '.implode(', ', $notCreated));
        }

        foreach ($acrossLine as $fk) {
            $this->verboseLine("    <comment>boundary key left behind:</comment> {$fk['child']}.{$fk['columns'][0]} → {$fk['parent']}");
        }

        foreach ($blocking as $fk) {
            $this->verboseLine("    <comment>platform key to drop:</comment> {$fk['child']}.{$fk['columns'][0]} → {$fk['parent']}");
        }

        if ($this->option('dry-run')) {
            $this->line('<comment>Dry run: nothing was written.</comment>');

            return self::SUCCESS;
        }

        if ($toCreate === [] && $onBoth === [] && $dropSet === []) {
            $this->info('The business schema already holds every inventory table.');

            return self::SUCCESS;
        }

        $triggered = DB::select(
            'select trigger_name, event_object_table from information_schema.triggers'
            .' where event_object_schema = ? and event_object_table in ('.$this->placeholders($inventory).')',
            array_merge([$platformDb], $inventory),
        );

        if ($triggered !== []) {
            $this->error('A moved table has triggers that `CREATE TABLE ... LIKE` would not carry: '
                .implode(', ', array_map(fn (object $row): string => $row->event_object_table.'.'.$row->trigger_name, $triggered)));
            $this->line('Move them by hand, then re-run.');

            return self::FAILURE;
        }

        $moveSet = array_merge($toCreate, $onBoth);

        $this->createTables($platformDb, $businessDb, $toCreate);
        $this->copyRows($platformDb, $businessDb, $moveSet);
        $mismatch = $this->verifyCounts($platformDb, $businessDb, $moveSet);

        if ($mismatch !== []) {
            $this->error('Row counts differ, so the platform tables stay where they are: '.implode(', ', $mismatch));
            $this->line('Drop the incomplete business copies, then re-run once the difference is explained.');

            return self::FAILURE;
        }

        $this->declareKeys($businessDb, $declare);

        if ($dropSet !== []) {
            $this->dropPlatformTables($platformDb, $dropSet, $blocking);
        }

        $this->info('Moved '.count($moveSet).' tables onto '.$businessDb.' and dropped '.count($dropSet).' platform copies.');
        $this->line('Reload a suite screen to prove the app reads the new schema.');

        return self::SUCCESS;
    }

    /**
     * Names the inventory tables that exist in one schema, in inventory order.
     *
     * @param  string[]  $tables
     * @return string[]
     */
    private function tablesIn(string $database, array $tables): array
    {
        $rows = DB::select(
            'select table_name from information_schema.tables where table_schema = ? and table_name in ('.$this->placeholders($tables).')',
            array_merge([$database], $tables),
        );

        $found = array_flip(array_map(static fn (object $row): string => strtolower($row->table_name), $rows));

        return array_values(array_filter($tables, static fn (string $table): bool => isset($found[$table])));
    }

    /**
     * Every foreign key declared in one schema, with its columns in order.
     *
     * @return array<int, array{child: string, name: string, columns: string[], parent: string, parentColumns: string[], onDelete: string, onUpdate: string}>
     */
    private function foreignKeys(string $database): array
    {
        $rows = DB::select(
            'select k.table_name child_table, k.constraint_name, k.column_name, k.referenced_table_name parent_table,
                    k.referenced_column_name, r.delete_rule, r.update_rule
             from information_schema.key_column_usage k
             join information_schema.referential_constraints r
               on r.constraint_schema = k.table_schema and r.constraint_name = k.constraint_name
             where k.table_schema = ? and k.referenced_table_name is not null
             order by k.table_name, k.constraint_name, k.ordinal_position',
            [$database],
        );

        $keys = [];

        foreach ($rows as $row) {
            $name = $row->child_table.'|'.$row->constraint_name;

            if (! isset($keys[$name])) {
                $keys[$name] = [
                    'child' => $row->child_table,
                    'name' => $row->constraint_name,
                    'columns' => [],
                    'parent' => $row->parent_table,
                    'parentColumns' => [],
                    'onDelete' => $row->delete_rule,
                    'onUpdate' => $row->update_rule,
                ];
            }

            $keys[$name]['columns'][] = $row->column_name;
            $keys[$name]['parentColumns'][] = $row->referenced_column_name;
        }

        return array_values($keys);
    }

    /**
     * Clone the platform structure onto the business schema.
     *
     * `CREATE TABLE ... LIKE` copies columns, indexes, primary keys and unique
     * keys but no foreign keys, so `declareKeys()` re-states them once every
     * parent table exists.
     *
     * @param  string[]  $tables
     */
    private function createTables(string $platformDb, string $businessDb, array $tables): void
    {
        $business = DB::connection(BusinessSchema::CONNECTION);
        $business->statement('set foreign_key_checks = 0');

        try {
            foreach ($tables as $table) {
                $business->statement(
                    'create table '.$this->qualify($businessDb, $table).' like '.$this->qualify($platformDb, $table),
                );
                $this->verboseLine("  created {$businessDb}.{$table}");
            }
        } finally {
            $business->statement('set foreign_key_checks = 1');
        }
    }

    /**
     * Carry the rows across, skipping any table the business copy already fills.
     *
     * Rows land before the foreign keys do, in schema order rather than
     * dependency order, so the checks stay off for the copy and `declareKeys()`
     * is the first statement that has to satisfy them.
     *
     * @param  string[]  $tables
     */
    private function copyRows(string $platformDb, string $businessDb, array $tables): void
    {
        $business = DB::connection(BusinessSchema::CONNECTION);
        $platform = (string) config('database.default');

        $pending = array_values(array_filter(
            $tables,
            fn (string $table): bool => $this->rowCount($businessDb, $table, BusinessSchema::CONNECTION) === 0
                && $this->rowCount($platformDb, $table, $platform) > 0,
        ));

        $business->statement('set foreign_key_checks = 0');

        try {
            $business->transaction(function () use ($business, $platformDb, $businessDb, $pending): void {
                foreach ($pending as $table) {
                    $copied = $business->affectingStatement(
                        'insert into '.$this->qualify($businessDb, $table)
                        .' select * from '.$this->qualify($platformDb, $table),
                    );
                    $this->verboseLine("  copied {$copied} rows into {$businessDb}.{$table}");
                }
            });
        } finally {
            $business->statement('set foreign_key_checks = 1');
        }
    }

    private function rowCount(string $database, string $table, string $connection): int
    {
        return (int) DB::connection($connection)
            ->selectOne('select count(*) cnt from '.$this->qualify($database, $table))->cnt;
    }

    /**
     * @param  string[]  $tables
     * @return string[] tables whose platform and business row counts disagree
     */
    private function verifyCounts(string $platformDb, string $businessDb, array $tables): array
    {
        $mismatch = [];

        foreach ($tables as $table) {
            $platform = $this->rowCount($platformDb, $table, (string) config('database.default'));
            $business = $this->rowCount($businessDb, $table, BusinessSchema::CONNECTION);

            if ($platform !== $business) {
                $mismatch[] = "{$table} ({$platform} → {$business})";
            }
        }

        return $mismatch;
    }

    /**
     * Re-declare the foreign keys that stay inside the business schema.
     *
     * @param  array<int, array<string, mixed>>  $keys
     */
    private function declareKeys(string $businessDb, array $keys): void
    {
        $business = DB::connection(BusinessSchema::CONNECTION);
        $existing = $business->select(
            'select constraint_name from information_schema.referential_constraints where constraint_schema = ?',
            [$businessDb],
        );
        $existing = array_flip(array_map(static fn (object $row): string => $row->constraint_name, $existing));

        $declared = 0;

        foreach ($keys as $fk) {
            if (isset($existing[$fk['name']])) {
                continue;
            }

            $business->statement(
                'alter table '.$this->qualify($businessDb, $fk['child'])
                .' add constraint '.$this->quote($fk['name'])
                .' foreign key ('.$this->columnList($fk['columns']).')'
                .' references '.$this->qualify($businessDb, $fk['parent']).' ('.$this->columnList($fk['parentColumns']).')'
                .' on delete '.$this->rule($fk['onDelete']).' on update '.$this->rule($fk['onUpdate']),
            );
            $declared++;
        }

        $this->line("  declared {$declared} of ".count($keys).' business-schema foreign keys');
    }

    /**
     * Drop the platform copies, and the keys that would refuse the drop.
     *
     * @param  string[]  $tables
     * @param  array<int, array<string, mixed>>  $blocking
     */
    private function dropPlatformTables(string $platformDb, array $tables, array $blocking): void
    {
        $platform = DB::connection((string) config('database.default'));

        foreach ($blocking as $fk) {
            $platform->statement('alter table '.$this->qualify($platformDb, $fk['child'])
                .' drop foreign key '.$this->quote($fk['name']));
            $this->line("  dropped cross-boundary key {$fk['child']}.{$fk['name']}");
        }

        $platform->statement('set foreign_key_checks = 0');

        try {
            foreach ($tables as $table) {
                $platform->statement('drop table '.$this->qualify($platformDb, $table));
                $this->line("  dropped {$platformDb}.{$table}");
            }
        } finally {
            $platform->statement('set foreign_key_checks = 1');
        }
    }

    /**
     * Which keys the move leaves behind or removes is audit detail, not the
     * summary an operator scans for.
     */
    private function verboseLine(string $message): void
    {
        if ($this->option('verbose')) {
            $this->line($message);
        }
    }

    private function isIdentifier(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_\-]+$/', $name) === 1;
    }

    private function qualify(string $database, string $table): string
    {
        return $this->quote($database).'.'.$this->quote($table);
    }

    private function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    /**
     * @param  string[]  $columns
     */
    private function columnList(array $columns): string
    {
        return implode(', ', array_map(fn (string $column): string => $this->quote($column), $columns));
    }

    private function rule(string $rule): string
    {
        return in_array($rule, ['CASCADE', 'SET NULL', 'RESTRICT', 'NO ACTION'], true) ? $rule : 'RESTRICT';
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
