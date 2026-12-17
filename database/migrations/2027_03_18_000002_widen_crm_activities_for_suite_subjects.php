<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One activity record for the whole suite.
 *
 * CRM already kept the only trail the platform had — a call, a meeting, a task
 * hung off a lead or a deal — so widening that table is the additive move, not a
 * second activities table the apps would then have to reconcile. A Desk note and
 * a Books follow-up land in the same rows, and the pair of columns the suite
 * already uses everywhere else (subject_type, subject_id) says what they hang on.
 *
 * `deal_id` and `lead_id` stay: they are the CRM-native links, they carry the
 * referential integrity, and dropping a column is outside the transformation
 * rule. They are simply a special case of the subject, backfilled here so the
 * two never disagree.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('crm_activities') || Schema::connection('business')->hasColumn('crm_activities', 'subject_type')) {
            return;
        }

        Schema::connection('business')->table('crm_activities', function (Blueprint $table): void {
            $table->string('subject_type', 40)->nullable()->after('notes');
            $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');
            $table->index(['workspace_id', 'subject_type', 'subject_id'], 'crm_activities_subject_index');
        });

        // A deal is the money in play, so an activity on both points at the deal.
        DB::connection('business')->table('crm_activities')
            ->whereNotNull('deal_id')
            ->update(['subject_type' => 'deal', 'subject_id' => DB::raw('deal_id')]);

        DB::connection('business')->table('crm_activities')
            ->whereNull('deal_id')
            ->whereNotNull('lead_id')
            ->update(['subject_type' => 'lead', 'subject_id' => DB::raw('lead_id')]);
    }

    public function down(): void
    {
        if (! Schema::connection('business')->hasTable('crm_activities') || ! Schema::connection('business')->hasColumn('crm_activities', 'subject_type')) {
            return;
        }

        Schema::connection('business')->table('crm_activities', function (Blueprint $table): void {
            $table->dropIndex('crm_activities_subject_index');
            $table->dropColumn(['subject_type', 'subject_id']);
        });
    }
};
