<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The gate in front of a stage: what must be true, and who may open it.
 *
 * A pipeline drifts the moment closing a deal is a judgement call. One seller
 * marks deals won with no amount on them, another wins a deal a viewer should
 * not have been able to win, and the forecast that reads those stages is wrong
 * without anybody deciding to be wrong. A gate says what a stage means in the
 * deal's own fields — the amount is filled in, the close date is set, a reason
 * is given — and stops the move with the sentence a person would have said.
 *
 * One gate per stage, because a stage either asks something or it does not. The
 * gate is read the moment a deal tries to enter, so changing it changes the next
 * move and never rewrites the deals already standing on the far side of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('crm_stages') || Schema::connection('business')->hasTable('crm_stage_gates')) {
            return;
        }

        Schema::connection('business')->create('crm_stage_gates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('pipeline_id')->constrained('crm_pipelines')->cascadeOnDelete();
            $table->foreignId('stage_id')->constrained('crm_stages')->cascadeOnDelete();
            $table->json('required_fields')->nullable();
            $table->bigInteger('min_amount')->default(0);
            $table->json('allowed_roles')->nullable();
            $table->json('allowed_from')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->unique(['pipeline_id', 'stage_id'], 'crm_stage_gates_stage_unique');
            $table->index(['workspace_id', 'stage_id'], 'crm_stage_gates_workspace_stage_index');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('crm_stage_gates');
    }
};
