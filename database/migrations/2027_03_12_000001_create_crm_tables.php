<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The selling side of the suite: who might buy, what is being chased, and the
 * stages it moves through.
 *
 * A lead is a stranger; a deal is money in play. Neither is a customer until the
 * lead converts, and the contact it becomes lives in the Books party list — one
 * contact book, not two that drift apart. Nothing here touches the ledger: a won
 * deal bills through a document, so revenue is still only ever posted once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_pipelines')) {
            return;
        }

        Schema::create('crm_pipelines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('description', 300)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['workspace_id', 'name']);
        });

        Schema::create('crm_stages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pipeline_id')->constrained('crm_pipelines')->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedTinyInteger('position');
            $table->unsignedTinyInteger('probability')->default(0);
            $table->boolean('is_won')->default(false);
            $table->boolean('is_lost')->default(false);
            $table->timestamps();

            $table->unique(['pipeline_id', 'position']);
            $table->index(['pipeline_id', 'is_won', 'is_lost']);
        });

        Schema::create('crm_leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('company', 160)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('source', 40)->default('other');
            $table->string('status', 20)->default('new');
            $table->string('industry', 80)->nullable();
            $table->bigInteger('value')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->text('notes')->nullable();
            $table->foreignId('owner_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('suite_members')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'source']);
            $table->index(['workspace_id', 'converted_at']);
        });

        Schema::create('crm_deals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
            $table->string('name', 160);
            $table->foreignId('pipeline_id')->constrained('crm_pipelines')->cascadeOnDelete();
            $table->foreignId('stage_id')->constrained('crm_stages')->restrictOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
            $table->foreignId('owner_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
            $table->bigInteger('amount')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('probability')->default(0);
            $table->date('expected_close_on')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('lost_reason', 200)->nullable();
            $table->foreignId('won_document_id')->nullable()->constrained('accounting_documents')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('suite_members')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
            $table->index(['stage_id', 'status']);
            $table->index(['workspace_id', 'expected_close_on']);
            $table->index(['workspace_id', 'party_id']);
        });

        Schema::create('crm_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
            $table->string('kind', 20)->default('task');
            $table->string('title', 200);
            $table->text('notes')->nullable();
            $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->cascadeOnDelete();
            $table->foreignId('assigned_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
            $table->dateTime('due_at')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('suite_members')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'kind', 'done_at']);
            $table->index(['workspace_id', 'due_at']);
            $table->index(['deal_id', 'done_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_activities');
        Schema::dropIfExists('crm_deals');
        Schema::dropIfExists('crm_leads');
        Schema::dropIfExists('crm_stages');
        Schema::dropIfExists('crm_pipelines');
    }
};
