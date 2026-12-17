<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The CHECK that gates where a trade order comes from was written against a
 * vocabulary the application never uses.
 *
 * TradeOrder::SOURCE_G2G is `g2g_agreement` and ContractService writes that value,
 * but 2026_11_22_000001 listed `agreement` — a string no writer produces. SQLite
 * ignores CHECK clauses, so the defect only shows on the real engine: every
 * government-to-government order answered 4025 and the endpoint returned a 500.
 * Nothing was ever stored under `agreement`, so replacing the constraint keeps
 * every row and simply admits the value the code has always written.
 */
return new class extends Migration
{
    private const TABLE = 'trade_orders';

    private const CONSTRAINT = 'chk_trade_orders_source';

    public function up(): void
    {
        if (! $this->constraintExists()) {
            return;
        }

        DB::statement('ALTER TABLE `'.self::TABLE.'` DROP CONSTRAINT `'.self::CONSTRAINT.'`');

        DB::statement('ALTER TABLE `'.self::TABLE.'` ADD CONSTRAINT `'.self::CONSTRAINT."` CHECK (source_type IN ('product', 'listing', 'quote', 'tender', 'g2g_agreement', 'manual'))");
    }

    public function down(): void
    {
        if (! $this->constraintExists()) {
            return;
        }

        DB::statement('ALTER TABLE `'.self::TABLE.'` DROP CONSTRAINT `'.self::CONSTRAINT.'`');

        DB::statement('ALTER TABLE `'.self::TABLE.'` ADD CONSTRAINT `'.self::CONSTRAINT."` CHECK (source_type IN ('product', 'listing', 'quote', 'tender', 'agreement', 'manual'))");
    }

    private function constraintExists(): bool
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return false;
        }

        return (int) DB::selectOne(
            'SELECT COUNT(*) AS aggregate FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?',
            [self::CONSTRAINT],
        )->aggregate > 0;
    }
};
