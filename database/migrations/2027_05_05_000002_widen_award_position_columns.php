<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Both columns are ordered by relative position, not counted by hand:
     * NominationService::shortlist() reads `max(position) + 1` and increments the
     * rest, and the admin rule form validates position up to 999. A tiny integer
     * holds neither, so a ballot past line 255 answered 1264 on MySQL while
     * SQLite stored the overflow without comment.
     *
     * @var list<string>
     */
    private const TABLES = [
        'award_nominees',
        'award_eligibility_rules',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'position')) {
                continue;
            }

            Schema::table($table, function (Blueprint $schema): void {
                $schema->unsignedInteger('position')->default(0)->change();
            });
        }
    }

    public function down(): void
    {
        // Narrowing would drop the rows the widening exists to keep.
    }
};
