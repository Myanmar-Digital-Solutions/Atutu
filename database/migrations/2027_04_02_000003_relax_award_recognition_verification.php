<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A verification code is for a credential a stranger might need to check.
 *
 * The first pass of this table made `verification_code` NOT NULL UNIQUE, which forced every
 * recognition row to carry one — including the badge and loyalty-points rows that a third
 * party will never look at. Making somebody paste a code that verifies nothing is not
 * security, it is noise that hides the one code that matters.
 *
 * `reference_number` stays required. It is the citable ledger id an operator quotes when a
 * member asks what they were given and when, and a row without one cannot be discussed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('award_recognitions', function (Blueprint $table) {
            $table->string('verification_code', 40)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Backfill rather than fail: a column cannot become NOT NULL while rows leave it empty.
        DB::table('award_recognitions')->whereNull('verification_code')
            ->update(['verification_code' => DB::raw('CONCAT("RVK-", reference_number)')]);

        Schema::table('award_recognitions', function (Blueprint $table) {
            $table->string('verification_code', 40)->nullable(false)->change();
        });
    }
};
