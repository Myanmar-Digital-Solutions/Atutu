<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rebrands the platform currency from MMK to ATT (name Atutu, symbol A).
 *
 * It is a rename, not a revaluation: one MMK unit becomes one ATT unit, so
 * balances, prices and FX rates keep their numbers. Code and seeders already
 * write ATT, so on a rebuilt database this only touches rows created by the
 * old column defaults; on a database that predates the rename it also converts
 * the historical rows, the prose that quotes amounts, and the defaults.
 */
return new class extends Migration
{
    private const FROM = 'MMK';

    private const TO = 'ATT';

    /**
     * Prose that embeds the currency in the text itself (notifications, demo
     * copy, generated narratives). Slugs are deliberately excluded so existing
     * URLs keep working.
     *
     * @var array<string, list<string>>
     */
    private const TEXT_COLUMNS = [
        'bill_products' => ['name'],
        'businesses' => ['name', 'name_local', 'description'],
        'delivery_events' => ['note'],
        'job_postings' => ['description'],
        'mingalarpar_market_offers' => ['title'],
        'mingalarpar_tiers' => ['perks'],
        'sim_actions' => ['narrative'],
        'user_notifications' => ['body', 'data'],
    ];

    /** @var list<array{table: string, column: string, default: string}>|null */
    private ?array $codeColumns = null;

    public function up(): void
    {
        $this->renameRegistryCurrency();
        $this->renameCurrencyCodes();
        $this->renameCurrencyDefaults();
        $this->rewriteCurrencyProse();
    }

    public function down(): void
    {
        // Additive-only project rule: roll back by restoring the pre-rename backup.
    }

    /**
     * The registry row itself. `code` is unique, so a database that already
     * carries ATT is left for the generic pass to reconcile.
     */
    private function renameRegistryCurrency(): void
    {
        if (! Schema::hasTable('currencies')) {
            return;
        }

        if (
            ! DB::table('currencies')->where('code', self::FROM)->exists()
            || DB::table('currencies')->where('code', self::TO)->exists()
        ) {
            return;
        }

        DB::table('currencies')
            ->where('code', self::FROM)
            ->update([
                'code' => self::TO,
                'name' => 'Atutu',
                'symbol' => 'A',
                'updated_at' => now(),
            ]);
    }

    private function renameCurrencyCodes(): void
    {
        foreach ($this->codeColumns() as $column) {
            DB::table($column['table'])->where($column['column'], self::FROM)->update([$column['column'] => self::TO]);
        }
    }

    /**
     * Databases built by the older migrations still carry DEFAULT 'MMK', which
     * would write the legacy code back on every insert that omits a currency.
     * SQLite cannot alter a column default; there the schema is rebuilt from
     * the corrected migrations instead.
     */
    private function renameCurrencyDefaults(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        $grammar = DB::getQueryGrammar();

        foreach ($this->codeColumns() as $column) {
            if ($column['default'] !== self::FROM) {
                continue;
            }

            DB::statement(
                'ALTER TABLE '.$grammar->wrapTable($column['table'])
                .' ALTER COLUMN '.$grammar->wrap($column['column'])
                .' SET DEFAULT '.DB::connection()->escape(self::TO)
            );
        }
    }

    private function rewriteCurrencyProse(): void
    {
        foreach (self::TEXT_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                $rows = DB::table($table)
                    ->select(['id', $column])
                    ->where(function ($query) use ($column): void {
                        $query->where($column, 'like', '%'.self::FROM.'%')
                            ->orWhere($column, 'like', '%Myanmar Kyat%')
                            ->orWhere($column, 'like', '%Ks%');
                    })
                    ->get();

                foreach ($rows as $row) {
                    $value = $this->prose((string) $row->{$column});

                    if ($value !== $row->{$column}) {
                        DB::table($table)->where('id', $row->id)->update([$column => $value]);
                    }
                }
            }
        }
    }

    private function prose(string $value): string
    {
        return (string) preg_replace(
            [
                '/Myanmar Kyat/',
                '/(?<![A-Za-z0-9])'.self::FROM.'(?![A-Za-z0-9])/',
                '/(?<![A-Za-z0-9])Ks(?![A-Za-z0-9])/',
            ],
            ['Atutu', self::TO, 'A'],
            $value,
        );
    }

    /**
     * Every column that stores a currency code (currency, currency_code,
     * base_currency, ...) with its default, read from the schema once.
     *
     * @return list<array{table: string, column: string, default: string}>
     */
    private function codeColumns(): array
    {
        if ($this->codeColumns !== null) {
            return $this->codeColumns;
        }

        $found = [];

        foreach (Schema::getTables() as $table) {
            $name = $table['name'];

            if (in_array($name, ['migrations', 'migrations_test', 'sqlite_sequence'], true)) {
                continue;
            }

            foreach (Schema::getColumns($name) as $column) {
                $type = strtolower((string) $column['type_name']);

                if (
                    ! str_contains(strtolower((string) $column['name']), 'currency')
                    || (! str_starts_with($type, 'varchar') && ! str_starts_with($type, 'char'))
                ) {
                    continue;
                }

                $found[] = [
                    'table' => $name,
                    'column' => (string) $column['name'],
                    'default' => trim((string) $column['default'], "'\""),
                ];
            }
        }

        return $this->codeColumns = $found;
    }
};
