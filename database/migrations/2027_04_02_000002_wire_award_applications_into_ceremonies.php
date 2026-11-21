<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wiring the ceremony to the entries that feed it.
 *
 * A category used to be nothing but a name on a ballot. To receive applications it has to
 * say three more things: which vertical of the platform it belongs to, what an applicant
 * must supply, and whether self-entries, crowd nominations, or both are accepted. Those
 * answers live on the category rather than in config because they are per-award facts that
 * an operator edits between seasons.
 *
 * The nominee default moves from `shortlisted` to `nominated`. A row that appears without
 * anybody deciding anything should be invisible, not on the ballot — the old default made
 * an unreviewed entry live by accident, which is the one failure an award cannot absorb.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('award_editions', function (Blueprint $table) {
            $table->boolean('allow_applications')->default(false)->after('max_nominations_per_member');
            $table->dateTime('application_opens_at')->nullable()->after('allow_applications');
            $table->dateTime('application_closes_at')->nullable()->after('application_opens_at');
            $table->unsignedSmallInteger('review_sla_days')->default(14)->after('application_closes_at');
        });

        Schema::table('award_categories', function (Blueprint $table) {
            $table->string('vertical', 40)->nullable()->after('icon');
            $table->json('application_fields')->nullable()->after('vertical');
            $table->boolean('allow_self_entry')->default(true)->after('application_fields');
            $table->boolean('allow_public_nomination')->default(true)->after('allow_self_entry');
            $table->unsignedTinyInteger('max_applications_per_member')->default(3)->after('allow_public_nomination');
            $table->dateTime('application_starts_at')->nullable()->after('max_applications_per_member');
            $table->dateTime('application_ends_at')->nullable()->after('application_starts_at');
            $table->unsignedSmallInteger('review_sla_days')->default(14)->after('application_ends_at');

            $table->index(['vertical', 'status'], 'award_categories_vertical_index');
        });

        Schema::table('award_nominees', function (Blueprint $table) {
            $table->foreignId('award_application_id')->nullable()->constrained('award_applications')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 16)->default('admin')->after('subject_user_id');
            $table->unsignedInteger('supports_count')->default(0)->after('nominations_count');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            // An entry that arrived from a member has to point back at the application it
            // came from, so a ballot line is never orphaned from the evidence behind it.
            $table->index('award_application_id', 'award_nominees_application_index');
            $table->index('subject_user_id', 'award_nominees_subject_index');
        });

        Schema::table('award_nominees', function (Blueprint $table) {
            $table->string('status', 20)->default('nominated')->change();
        });

        // The winner used to be announced to whoever filed the suggestion, because
        // `user_id` on a nominee has always meant the supporter. Copy the identity the
        // award is actually about onto the new column before any code relies on it.
        DB::statement(<<<'SQL'
            UPDATE award_nominees
               SET subject_user_id = (SELECT v.user_id FROM vendors v WHERE v.id = award_nominees.vendor_id)
             WHERE subject_user_id IS NULL
               AND vendor_id IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        Schema::table('award_nominees', function (Blueprint $table) {
            $table->dropIndex('award_nominees_subject_index');
            $table->dropIndex('award_nominees_application_index');
            $table->dropColumn([
                'award_application_id',
                'subject_user_id',
                'source',
                'supports_count',
                'reviewed_by',
                'reviewed_at',
            ]);
        });

        Schema::table('award_categories', function (Blueprint $table) {
            $table->dropIndex('award_categories_vertical_index');
            $table->dropColumn([
                'vertical',
                'application_fields',
                'allow_self_entry',
                'allow_public_nomination',
                'max_applications_per_member',
                'application_starts_at',
                'application_ends_at',
                'review_sla_days',
            ]);
        });

        Schema::table('award_editions', function (Blueprint $table) {
            $table->dropColumn(['allow_applications', 'application_opens_at', 'application_closes_at', 'review_sla_days']);
        });
    }
};
