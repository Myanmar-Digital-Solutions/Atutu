<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lead record a seller actually works, not just a name in a funnel.
 *
 * CRM Phase 2 asks for the Zoho-shaped lead: a person with a first and last name,
 * a company, an address, a rating, a score and a number of their own. The row
 * already existed and already carried the money and ownership columns, so this is
 * the additive widening the platform map calls for — nullable columns only, no
 * re-typing of what a live workspace has already stored.
 *
 * Two columns are worth naming. `number` is the human reference a seller reads off
 * a list (`LD-0007`); the id stays internal, as everywhere else in the suite.
 * `score` is written by the scoring rule, never typed, so a list can be ordered by
 * it and an automation can act on it without trusting a hand.
 *
 * A deleted lead is soft-deleted. History, attachments and a conversion record that
 * points at it must survive the click that removed it from a list.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('crm_leads') || Schema::connection('business')->hasColumn('crm_leads', 'first_name')) {
            return;
        }

        Schema::connection('business')->table('crm_leads', function (Blueprint $table): void {
            $table->string('number', 20)->nullable()->after('workspace_id');
            $table->string('first_name', 80)->nullable()->after('name');
            $table->string('last_name', 80)->nullable()->after('first_name');
            $table->string('mobile', 40)->nullable()->after('phone');
            $table->string('website', 160)->nullable()->after('mobile');
            $table->string('country', 80)->nullable()->after('industry');
            $table->string('state', 80)->nullable()->after('country');
            $table->string('city', 80)->nullable()->after('state');
            $table->string('address', 300)->nullable()->after('city');
            $table->unsignedTinyInteger('rating')->default(0)->after('address');
            $table->unsignedTinyInteger('score')->default(0)->after('rating');
            $table->bigInteger('annual_revenue')->default(0)->after('score');
            $table->unsignedInteger('employees')->default(0)->after('annual_revenue');
            $table->timestamp('qualified_at')->nullable()->after('converted_at');
            $table->unsignedBigInteger('converted_by')->nullable()->after('converted_at');
            $table->foreignId('duplicate_of_lead_id')->nullable()
                ->constrained('crm_leads')->nullOnDelete()->after('converted_by');
            $table->softDeletes();

            $table->unique(['workspace_id', 'number'], 'crm_leads_workspace_number_unique');
            $table->index(['workspace_id', 'rating'], 'crm_leads_workspace_rating_index');
            $table->index(['workspace_id', 'score'], 'crm_leads_workspace_score_index');
            $table->index(['workspace_id', 'qualified_at'], 'crm_leads_workspace_qualified_index');
            $table->index(['workspace_id', 'deleted_at'], 'crm_leads_workspace_deleted_index');
        });

        // Rows saved before this column existed keep working: the running number
        // is filled from the counter, so a backfilled number and a number handed
        // out tomorrow cannot collide on the unique index above.
        DB::connection('business')->table('crm_leads')->orderBy('id')->get(['id', 'workspace_id'])->each(function (object $row): void {
            $next = (int) DB::connection('business')->table('suite_sequences')
                ->where('workspace_id', $row->workspace_id)
                ->where('key', 'crm.leads')
                ->value('current');

            $next++;

            DB::connection('business')->table('suite_sequences')->updateOrInsert(
                ['workspace_id' => $row->workspace_id, 'key' => 'crm.leads'],
                ['current' => $next, 'updated_at' => now(), 'created_at' => now()],
            );

            DB::connection('business')->table('crm_leads')->where('id', $row->id)->update([
                'number' => 'LD-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT),
            ]);
        });
    }

    public function down(): void
    {
        if (! Schema::connection('business')->hasTable('crm_leads')) {
            return;
        }

        Schema::connection('business')->table('crm_leads', function (Blueprint $table): void {
            $table->dropUnique('crm_leads_workspace_number_unique');
            $table->dropIndex('crm_leads_workspace_rating_index');
            $table->dropIndex('crm_leads_workspace_score_index');
            $table->dropIndex('crm_leads_workspace_qualified_index');
            $table->dropIndex('crm_leads_workspace_deleted_index');
        });

        Schema::connection('business')->table('crm_leads', function (Blueprint $table): void {
            $table->dropColumn([
                'number',
                'first_name',
                'last_name',
                'mobile',
                'website',
                'country',
                'state',
                'city',
                'address',
                'rating',
                'score',
                'annual_revenue',
                'employees',
                'qualified_at',
                'converted_by',
                'duplicate_of_lead_id',
                'deleted_at',
            ]);
            $table->index('converted_by');
        });
    }
};
