<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../scripts/ci/DestructiveMigrationScanner.php';

class DestructiveMigrationScannerTest extends TestCase
{
    public function test_additive_migration_is_clean(): void
    {
        $source = <<<'PHP'
<?php
return new class extends Migration {
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            $table->string('note')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropColumn('note');
        });
    }
};
PHP;

        $this->assertSame([], \DestructiveMigrationScanner::violations($source));
    }

    public function test_drop_column_in_up_is_reported(): void
    {
        $source = <<<'PHP'
<?php
return new class extends Migration {
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropColumn('business_id');
        });
    }
};
PHP;

        $this->assertContains('dropColumn', \DestructiveMigrationScanner::violations($source));
    }

    public function test_drop_table_in_up_is_reported(): void
    {
        $source = <<<'PHP'
<?php
return new class extends Migration {
    public function up(): void
    {
        Schema::dropIfExists('legacy_table');
    }
};
PHP;

        $this->assertContains('dropIfExists', \DestructiveMigrationScanner::violations($source));
    }

    public function test_raw_drop_statement_is_reported(): void
    {
        $source = <<<'PHP'
<?php
return new class extends Migration {
    public function up(): void
    {
        DB::statement('ALTER TABLE vendors DROP COLUMN business_id');
    }
};
PHP;

        $this->assertContains('raw DROP statement', \DestructiveMigrationScanner::violations($source));
    }

    public function test_mentions_in_comments_are_ignored(): void
    {
        $source = <<<'PHP'
<?php
return new class extends Migration {
    public function up(): void
    {
        // Never call ->dropColumn() here.
        Schema::table('vendors', fn (Blueprint $table) => $table->string('note')->nullable());
    }
};
PHP;

        $this->assertSame([], \DestructiveMigrationScanner::violations($source));
    }

    public function test_string_braces_do_not_break_up_body_detection(): void
    {
        $source = <<<'PHP'
<?php
return new class extends Migration {
    public function up(): void
    {
        DB::table('settings')->insert(['value' => '{"nested": {"json": true}}']);
        Schema::table('vendors', function (Blueprint $table): void {
            $table->string('note')->nullable();
        });
    }
    public function down(): void {}
};
PHP;

        $this->assertSame([], \DestructiveMigrationScanner::violations($source));
    }

    public function test_constraint_changes_are_not_failures(): void
    {
        $source = <<<'PHP'
<?php
return new class extends Migration {
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropUnique(['business_id']);
            $table->index('business_id');
        });
    }
};
PHP;

        $this->assertSame([], \DestructiveMigrationScanner::violations($source));
        $this->assertContains('dropUnique', \DestructiveMigrationScanner::constraintChanges($source));
    }

    public function test_repository_migrations_have_no_unapproved_destruction(): void
    {
        $allowlist = [
            '2026_11_30_000003_create_business_vendor_table.php',
            '2026_11_21_000001_align_moments_with_wechat.php',
        ];

        $failures = [];

        foreach (glob(__DIR__.'/../../database/migrations/*.php') ?: [] as $path) {
            if (in_array(basename($path), $allowlist, true)) {
                continue;
            }

            $violations = \DestructiveMigrationScanner::violations((string) file_get_contents($path));

            if ($violations !== []) {
                $failures[basename($path)] = $violations;
            }
        }

        $this->assertSame([], $failures);
    }
}
