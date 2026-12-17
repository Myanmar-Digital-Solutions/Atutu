<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What changed on a lead, and what its conversion produced.
 *
 * `crm_lead_history` is the field-level trail: a status that moved, an owner who
 * changed hands, a score a rule rewrote, each with the value it left and the value
 * it took, so a seller can answer "who turned this lead down?" without a guess.
 * The suite activity trail stays what it was — the human record of calls, meetings
 * and notes — because a diff is not something anyone would choose to read as a
 * timeline, and one table serving both would make neither legible.
 *
 * `crm_lead_conversions` is written once, in the same transaction as the contact it
 * made. The unique pair (workspace, lead) is the real guard against a double
 * conversion: a seller who clicks twice, a retry after a timeout and an automation
 * that fires on the same lead all meet that index instead of making a second
 * customer in Books. `crm_leads.converted_at` and `converted_by` remain the fast
 * read; this row is the evidence.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('crm_leads')) {
            return;
        }

        if (! Schema::connection('business')->hasTable('crm_lead_history')) {
            Schema::connection('business')->create('crm_lead_history', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('lead_id')->constrained('crm_leads')->cascadeOnDelete();
                $table->unsignedBigInteger('actor_member_id')->nullable();
                $table->string('action', 30);
                $table->string('field', 60)->nullable();
                $table->string('old_value', 300)->nullable();
                $table->string('new_value', 300)->nullable();
                $table->string('notes', 300)->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'lead_id', 'id'], 'crm_lead_history_lead_index');
                $table->index(['workspace_id', 'action', 'created_at'], 'crm_lead_history_action_time_index');
                $table->index('actor_member_id');
            });
        }

        if (! Schema::connection('business')->hasTable('crm_lead_conversions')) {
            Schema::connection('business')->create('crm_lead_conversions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('lead_id')->constrained('crm_leads')->cascadeOnDelete();
                $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
                $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->nullOnDelete();
                $table->unsignedBigInteger('actor_member_id')->nullable();
                $table->timestamp('converted_at');
                $table->timestamps();

                $table->unique(['workspace_id', 'lead_id'], 'crm_lead_conversions_workspace_lead_unique');
                $table->index(['workspace_id', 'party_id'], 'crm_lead_conversions_party_index');
                $table->index(['workspace_id', 'converted_at'], 'crm_lead_conversions_time_index');
                $table->index('actor_member_id');
            });

            // Conversions that already happened stay evidence, not a gap in the
            // record: a lead that already carries a contact gets its row backfilled.
            DB::connection('business')->table('crm_leads')
                ->whereNotNull('party_id')
                ->whereNotNull('converted_at')
                ->orderBy('id')
                ->get(['id', 'workspace_id', 'party_id', 'converted_at', 'created_by'])
                ->each(static function (object $lead): void {
                    $deal = DB::connection('business')->table('crm_deals')->where('lead_id', $lead->id)->orderBy('id')->value('id');

                    DB::connection('business')->table('crm_lead_conversions')->insert([
                        'workspace_id' => $lead->workspace_id,
                        'lead_id' => $lead->id,
                        'party_id' => $lead->party_id,
                        'deal_id' => $deal,
                        'actor_member_id' => $lead->created_by,
                        'converted_at' => $lead->converted_at,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('crm_lead_conversions');
        Schema::connection('business')->dropIfExists('crm_lead_history');
    }
};
