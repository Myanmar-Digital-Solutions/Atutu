<?php

namespace Tests\Feature;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;
use Throwable;

/**
 * The line between `atutu` and `atutu_business`.
 *
 * Nothing here talks to a database: the split is a property of the code, so the
 * checks read the source and the model classes instead of running queries. That
 * keeps them meaningful on a checkout where both halves still share one schema,
 * and they fail the moment a table is routed to only one of the two sides.
 */
class BusinessSchemaBoundaryTest extends TestCase
{
    public function test_every_model_sits_on_the_connection_that_owns_its_table(): void
    {
        $offPlatform = [];
        $onBusinessInVain = [];
        $models = $this->models();

        // Every scan here has to prove it looked at something, because an empty
        // list would make all of these assertions green for the wrong reason.
        $this->assertGreaterThan(400, count($models), 'The model scan found too little to check.');

        foreach ($models as $class) {
            $model = new $class;
            $table = $model->getTable();
            $connection = $model->getConnectionName();

            if (BusinessSchema::owns($table)) {
                // A null connection means "the default one", which after the
                // split is the wrong schema for these rows.
                if ($connection !== BusinessSchema::CONNECTION) {
                    $offPlatform[] = $class.' -> '.$table;
                }
            } elseif ($connection === BusinessSchema::CONNECTION) {
                $onBusinessInVain[] = $class.' -> '.$table;
            }
        }

        $this->assertSame([], $offPlatform, 'These models read a business table off the platform connection.');
        $this->assertSame([], $onBusinessInVain, 'These models point at the business connection but own no business table.');
    }

    public function test_every_tenant_model_is_in_the_business_inventory(): void
    {
        $undeclared = [];
        $tenantModels = 0;

        foreach ($this->models() as $class) {
            if (! in_array(BelongsToWorkspace::class, class_uses_recursive($class), true)) {
                continue;
            }
            $tenantModels++;
            $table = (new $class)->getTable();

            if (! BusinessSchema::owns($table)) {
                $undeclared[] = $class.' -> '.$table;
            }
        }

        $this->assertGreaterThan(30, $tenantModels, 'Too few tenant models were found to prove the inventory covers them.');
        $this->assertSame([], $undeclared, 'These tenant-owned models have a table missing from BusinessSchema::TABLES.');
    }

    public function test_the_inventory_never_lists_a_table_that_stays_with_the_accounts(): void
    {
        $collisions = [];

        foreach (BusinessSchema::TABLES as $table) {
            if (in_array($table, BusinessSchema::TENANT_REGISTRY_TABLES, true)) {
                $collisions[] = $table.' is the tenant registry and must stay with the accounts';
            }
            if (in_array($table, BusinessSchema::PLATFORM_COUNTERPARTS, true)) {
                $collisions[] = $table.' is listed as both a business and a platform table';
            }
        }

        $this->assertSame([], $collisions, 'The business inventory overlaps a set it must not contain.');
    }

    public function test_migrations_route_every_table_to_the_connection_that_owns_it(): void
    {
        $businessOnPlatform = [];
        $platformOnBusiness = [];
        $statements = 0;
        $migrations = $this->files('database/migrations');

        $this->assertGreaterThan(200, count($migrations), 'The migration scan found too little to check.');

        foreach ($migrations as $file) {
            $code = file_get_contents($file);

            preg_match_all(
                "/Schema::(?:connection\\('([^']+)'\\)\\s*->\\s*)?(create|table|dropIfExists|drop|hasTable|hasColumn|rename)\\s*\\(\\s*['\\\"]([^'\\\"]*)['\\\"](?:\\s*,\\s*['\\\"]([^'\\\"]*)['\\\"])?/",
                $code,
                $matches,
                PREG_SET_ORDER,
            );

            foreach ($matches as $m) {
                $statements++;

                // `rename` names both sides; elsewhere the second string literal
                // is a column, an index name, or not a table at all.
                $tables = $m[2] === 'rename' && ($m[4] ?? '') !== '' ? [$m[3], $m[4]] : [$m[3]];

                foreach ($tables as $table) {
                    $routed = $m[1] === BusinessSchema::CONNECTION;

                    if (BusinessSchema::owns($table) && ! $routed) {
                        $businessOnPlatform[] = basename($file).": Schema::{$m[2]}('{$table}')";
                    } elseif (! BusinessSchema::owns($table) && $routed) {
                        $platformOnBusiness[] = basename($file).": Schema::connection('business')->{$m[2]}('{$table}')";
                    }
                }
            }
        }

        $this->assertGreaterThan(500, $statements, 'The migration scan matched too few Schema statements to prove anything.');
        $this->assertSame([], $businessOnPlatform, 'These migration statements build business tables on the platform connection.');
        $this->assertSame([], $platformOnBusiness, 'These migration statements build platform tables on the business connection.');
    }

    /**
     * A relation whose related model names no connection inherits its
     * parent's, so a business model pointing at an account would read
     * `atutu_business.users` and find nothing. Both sides have to say where
     * they live for `$ticket->assignee` to be the same row either way.
     */
    public function test_relations_land_their_related_model_on_the_right_connection(): void
    {
        $misplaced = [];
        $unresolved = [];
        $checked = 0;

        foreach ($this->models() as $class) {
            $parent = new $class;

            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();

                if (! $type instanceof ReflectionNamedType
                    || ! is_subclass_of($type->getName(), Relation::class)
                    || $method->getNumberOfRequiredParameters() > 0
                    || $method->isStatic()
                    // The related class of a `morphTo` is only known per row.
                    || is_a($type->getName(), MorphTo::class, true)) {
                    continue;
                }

                try {
                    $related = $parent->{$method->getName()}()->getRelated();
                } catch (Throwable $e) {
                    $unresolved[] = $class.'::'.$method->getName().'(): '.$e->getMessage();

                    continue;
                }

                $checked++;
                $expected = BusinessSchema::owns($related->getTable())
                    ? BusinessSchema::CONNECTION
                    : (string) config('database.default');

                if (($related->getConnectionName() ?? (string) config('database.default')) !== $expected) {
                    $misplaced[] = $class.'::'.$method->getName().'() -> '.$related->getTable()
                        .' on '.($related->getConnectionName() ?? 'the default');
                }
            }
        }

        $this->assertSame([], array_values(array_unique($unresolved)), 'These relations could not be evaluated, so the boundary is unproven.');
        // A scan that found nothing would pass every assertion below, so the
        // coverage number is part of the contract.
        $this->assertGreaterThan(1000, $checked, 'The relation scan found too little to prove the boundary.');
        $this->assertSame([], $misplaced, 'These relations resolve on the wrong side of the schema line.');
    }

    public function test_code_never_names_a_table_on_the_wrong_connection(): void
    {
        $offPlatform = [];
        $platformOnBusiness = [];
        $scanned = 0;

        foreach (['app', 'database/seeders', 'tests'] as $dir) {
            foreach ($this->files($dir) as $file) {
                $scanned++;
                $relative = basename(dirname($file)).'/'.basename($file);
                $code = file_get_contents($file);

                // A bare call runs on the default connection; only the explicit
                // `connection('business')` form is routed.
                preg_match_all("/DB::table\(\s*['\"]([^'\"]+)['\"]/", $code, $bare);

                foreach (array_unique($bare[1]) as $table) {
                    // `customers as c` names the table before the alias.
                    $table = preg_replace('/\s+as\s+\w+$/i', '', $table);

                    if (BusinessSchema::owns($table)) {
                        $offPlatform[] = $relative.": DB::table('{$table}')";
                    }
                }

                preg_match_all("/DB::connection\('([^']+)'\)->table\(\s*['\"]([^'\"]+)['\"]/", $code, $routed, PREG_SET_ORDER);

                foreach ($routed as $m) {
                    $table = preg_replace('/\s+as\s+\w+$/i', '', $m[2]);

                    if ($m[1] === BusinessSchema::CONNECTION && ! BusinessSchema::owns($table)) {
                        // The message is assembled so that the scan does not find
                        // its own wording and report it as a query.
                        $platformOnBusiness[] = $relative.': '.$table.' on the business connection';
                    }
                }

                // Raw SQL is invisible to the connection a builder started on,
                // so a business table in a string is a decision for a human.
                foreach ($this->businessTablesInStrings($code) as $table) {
                    $offPlatform[] = $relative.": raw SQL names {$table}";
                }
            }
        }

        $this->assertGreaterThan(1500, $scanned, 'The source scan found too little to prove the boundary.');
        $this->assertSame([], $offPlatform, 'These queries read business tables without naming the business connection.');
        $this->assertSame([], $platformOnBusiness, 'These queries name a platform table on the business connection.');
    }

    /**
     * @return array<int, class-string<Model>>
     */
    private function models(): array
    {
        $found = [];

        foreach ($this->files('app') as $file) {
            // Derived from the path tail, because `base_path()` and the
            // directory iterator do not agree on which way the slashes lean.
            $forward = str_replace('\\', '/', $file);
            $at = strrpos($forward, '/app/');

            if ($at === false || ! str_contains(substr($forward, $at), '/Models/')) {
                continue;
            }
            $class = 'App\\'.substr(str_replace('/', '\\', substr($forward, $at + 5)), 0, -4);

            if (! class_exists($class)) {
                continue;
            }
            $reflector = new ReflectionClass($class);
            if ($reflector->isAbstract() || ! $reflector->isSubclassOf(Model::class)) {
                continue;
            }
            $found[] = $class;
        }

        sort($found);

        return $found;
    }

    /**
     * Business tables reachable only through a query string, where the
     * connection was already chosen and the schema cannot follow.
     *
     * @return array<int, string>
     */
    private function businessTablesInStrings(string $code): array
    {
        $hits = [];

        preg_match_all("/(?:'|\")((?:[^\r\n'\"\\\\]|\\\\.)*)(?:'|\")/", $code, $strings);

        foreach ($strings[1] as $text) {
            if (! preg_match('/\b(?:from|join|into|update)\b/i', $text)) {
                continue;
            }
            preg_match_all('/\b(?:from|join|into|update)\s+`?([a-z_][a-z0-9_]*)`?/i', $text, $tables);

            foreach (array_unique($tables[1]) as $table) {
                if (BusinessSchema::owns($table) && ! Str::contains(strtolower($text), BusinessSchema::CONNECTION)) {
                    $hits[] = $table;
                }
            }
        }

        return array_values(array_unique($hits));
    }

    /**
     * @return array<int, string>
     */
    private function files(string $relativeDir, string $pattern = '*.php'): array
    {
        $root = base_path(str_replace('/', DIRECTORY_SEPARATOR, $relativeDir));

        if (! is_dir($root)) {
            return [];
        }

        $found = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if ($file->isFile() && fnmatch($pattern, $file->getFilename())) {
                $found[] = $file->getPathname();
            }
        }

        sort($found);

        return $found;
    }
}
