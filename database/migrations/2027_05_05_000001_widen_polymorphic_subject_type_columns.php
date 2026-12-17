<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The six audit and event tables that name the class a change was about wrote
 * it into a column narrower than a class name can be.
 *
 * `subject_type` holds a fully qualified model name, and the longest one this
 * application ships is 57 characters (`App\Modules\BusinessAccounts\Models\
 * BusinessAddonPurchase`). `trade_audit_events` allotted 40 and
 * `pointbid_gamification_events` 60, so the row either fails outright on MySQL
 * with 1406 "Data too long" or — on the SQLite the tests ran on — is stored in
 * full and teaches nothing. The rest are widened in the same pass so a longer
 * namespace cannot re-open this at the next module.
 *
 * 191 is what Laravel's own `morphs()` uses, and every one of these columns is
 * indexed, so a longer width would run into the utf8mb4 index prefix limit.
 */
return new class extends Migration
{
    private const WIDTH = 191;

    /**
     * @var array<string, bool> table => whether the column stays nullable
     */
    private const TABLES = [
        'trade_audit_events' => false,
        'pointbid_gamification_events' => false,
        'trade_screening_results' => false,
        'trade_risk_flags' => false,
        'pointbid_audit_events' => true,
        'audit_logs' => true,
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $nullable) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            Schema::table($table, function (Blueprint $schema) use ($nullable): void {
                $column = $schema->string('subject_type', self::WIDTH);

                $nullable ? $column->nullable()->change() : $column->change();
            });
        }
    }

    /**
     * Deliberately empty. Narrowing the column back would truncate the rows this
     * migration exists to protect, which is the opposite of a rollback.
     */
    public function down(): void {}
};
