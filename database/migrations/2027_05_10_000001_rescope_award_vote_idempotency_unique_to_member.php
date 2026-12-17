<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * award_votes_idempotency_unique was tightened to (user_id, idempotency_key) in
 * 2027_03_09_000002, but that file was edited after it had already run, so the
 * live table still carries the single-column index and keeps rejecting a second
 * member's ballot whenever two clients invent the same key. Widening the
 * uniqueness can never strand rows that the narrower index accepted, so the
 * rebuild is safe on a populated table; it is skipped wherever the index already
 * matches the declared shape, which is every database built from migrations after
 * that edit (including both test lanes).
 */
return new class extends Migration
{
    private const INDEX = 'award_votes_idempotency_unique';

    /** @var list<string> */
    private const WANTED = ['user_id', 'idempotency_key'];

    public function up(): void
    {
        if (! Schema::hasTable('award_votes')) {
            return;
        }

        $current = $this->indexColumns();

        if ($current === self::WANTED) {
            return;
        }

        if ($current !== null) {
            Schema::table('award_votes', function (Blueprint $table): void {
                $table->dropUnique(self::INDEX);
            });
        }

        Schema::table('award_votes', function (Blueprint $table): void {
            $table->unique(self::WANTED, self::INDEX);
        });
    }

    public function down(): void
    {
        // Restoring the single-column index would re-impose the collision this
        // migration removes, and rows that differ only by user already exist.
    }

    /**
     * @return list<string>|null the index columns, or null when it is absent
     */
    private function indexColumns(): ?array
    {
        foreach (Schema::getIndexes('award_votes') as $index) {
            if (mb_strtolower((string) ($index['name'] ?? '')) !== self::INDEX) {
                continue;
            }

            return array_map(
                static fn (?string $column): string => mb_strtolower((string) $column),
                array_values($index['columns'] ?? []),
            );
        }

        return null;
    }
};
