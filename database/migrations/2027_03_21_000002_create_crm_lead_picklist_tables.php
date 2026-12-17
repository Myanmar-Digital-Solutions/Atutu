<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead statuses and sources a workspace can spell its own way.
 *
 * The code still owns the meanings it branches on — a lead is only convertible
 * when its status says so — but which statuses exist, what they are called, what
 * order a seller sees them in and which ones are switched off is workspace
 * configuration. A shop that buys leads from Facebook should not have to read
 * "social" and a workspace that has stopped exhibiting should not list "exhibition".
 *
 * `crm_leads.status` and `crm_leads.source` keep storing the key, not a row id:
 * a stored key survives a rename, a retire and a re-order, and a lead written by
 * an import before the picklist was configured still reads correctly. Rows here
 * are the vocabulary; a missing row means the default of that key still applies,
 * which is why nothing in this migration has to fan out over existing workspaces.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('crm_leads')) {
            return;
        }

        if (! Schema::connection('business')->hasTable('crm_lead_statuses')) {
            Schema::connection('business')->create('crm_lead_statuses', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('key', 40);
                $table->string('label', 80);
                $table->smallInteger('position')->default(0);
                $table->string('color', 20)->nullable();
                $table->boolean('is_workable')->default(true);
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['workspace_id', 'key'], 'crm_lead_statuses_workspace_key_unique');
                $table->index(['workspace_id', 'is_active', 'position'], 'crm_lead_statuses_active_position_index');
            });
        }

        if (! Schema::connection('business')->hasTable('crm_lead_sources')) {
            Schema::connection('business')->create('crm_lead_sources', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('key', 40);
                $table->string('label', 80);
                $table->smallInteger('position')->default(0);
                $table->string('color', 20)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['workspace_id', 'key'], 'crm_lead_sources_workspace_key_unique');
                $table->index(['workspace_id', 'is_active', 'position'], 'crm_lead_sources_active_position_index');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('crm_lead_sources');
        Schema::connection('business')->dropIfExists('crm_lead_statuses');
    }
};
