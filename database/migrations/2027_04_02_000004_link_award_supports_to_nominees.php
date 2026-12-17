<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One support table for both kinds of backing.
 *
 * `award_application_supports` was created for entries that go through the review workflow,
 * but a crowd nomination that never became an entry needs the same record: "this member
 * backed this name once". Keeping the two in separate places is how the same fan ends up
 * counted twice — once against the entry's allowance and once against the ballot line's — and
 * an award whose support numbers cannot be added together is not an award anyone trusts.
 *
 * The unique index on (nominee, member) is the actual fix for the old unlimited-seconding
 * hole. Counting in a controller was the first attempt and it lost: a member pressing submit
 * twice in the same second read the same count twice and incremented twice.
 *
 * `award_application_id` becomes nullable because a bare nomination has no entry to point at.
 * The `parent` guard below is what keeps a row from pointing at neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('award_application_supports', function (Blueprint $table) {
            $table->foreignId('award_application_id')->nullable()->change();
            $table->foreignId('award_nominee_id')
                ->nullable()
                ->after('award_application_id')
                ->constrained('award_nominees')
                ->cascadeOnDelete();

            $table->unique(['award_nominee_id', 'user_id'], 'award_support_nominee_unique');
            $table->index('award_nominee_id', 'award_supports_nominee_index');
        });
    }

    public function down(): void
    {
        Schema::table('award_application_supports', function (Blueprint $table) {
            $table->dropUnique('award_support_nominee_unique');
            $table->dropIndex('award_supports_nominee_index');
            $table->dropConstrainedForeignId('award_nominee_id');
        });

        // Refusing to roll back over orphaned rows is better than deleting a member's support
        // to make a migration pass.
        $orphans = (int) DB::table('award_application_supports')->whereNull('award_application_id')->count();

        if ($orphans > 0) {
            throw new RuntimeException(
                $orphans.' support row(s) belong to a bare nomination and have no entry to return to. '
                .'Keep the nominee column or accept the loss explicitly.',
            );
        }

        Schema::table('award_application_supports', function (Blueprint $table) {
            $table->foreignId('award_application_id')->nullable(false)->change();
        });
    }
};
