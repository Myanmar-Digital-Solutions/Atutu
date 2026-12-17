<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../scripts/ci/MigrationImmutabilityScanner.php';

class MigrationImmutabilityScannerTest extends TestCase
{
    public function test_formatting_only_change_keeps_the_fingerprint(): void
    {
        $before = <<<'PHP'
<?php
return new class extends Migration
{
    public function up(): void
    {
        // widen the column
        Schema::table('crm_stages', function (Blueprint $schema): void {
            $schema->unsignedInteger('position')->change();
        });
    }
};
PHP;

        $after = <<<'PHP'
<?php
return new class extends Migration
{
    public function up(): void
    {

    Schema::table('crm_stages', function (Blueprint $schema): void {
        $schema->unsignedInteger('position')->change();
    });
    }
};
PHP;

        $this->assertSame(
            \MigrationImmutabilityScanner::fingerprint($before),
            \MigrationImmutabilityScanner::fingerprint($after),
        );
    }

    public function test_a_changed_statement_moves_the_fingerprint(): void
    {
        $before = <<<'PHP'
<?php
$table->unsignedTinyInteger('position');
PHP;
        $after = <<<'PHP'
<?php
$table->unsignedInteger('position');
PHP;

        $this->assertNotSame(
            \MigrationImmutabilityScanner::fingerprint($before),
            \MigrationImmutabilityScanner::fingerprint($after),
        );
    }

    public function test_crlf_checkout_matches_the_lf_blob(): void
    {
        $this->assertSame(
            \MigrationImmutabilityScanner::fingerprint("<?php\n\$table->id();\n"),
            \MigrationImmutabilityScanner::fingerprint("<?php\r\n\$table->id();\r\n"),
        );
    }

    public function test_edited_and_deleted_files_are_reported_and_new_ones_are_not(): void
    {
        $recorded = [
            '2027_01_01_000001_a.php' => 'hash-a',
            '2027_01_02_000001_b.php' => 'hash-b',
            '2027_01_03_000001_c.php' => 'hash-c',
        ];
        $current = [
            '2027_01_01_000001_a.php' => 'hash-a',
            '2027_01_02_000001_b.php' => 'hash-b-rewritten',
            '2027_01_04_000001_d.php' => 'hash-d',
        ];

        $this->assertSame([
            'changed' => ['2027_01_02_000001_b.php'],
            'added' => ['2027_01_04_000001_d.php'],
            'removed' => ['2027_01_03_000001_c.php'],
        ], \MigrationImmutabilityScanner::compare($recorded, $current));
    }
}
