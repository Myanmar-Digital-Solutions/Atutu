<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The workflow engine and the approval and scheduling services around it.
 *
 * The suite's flat rules (`suite_automations`) remain in service; this engine is
 * the normalized successor: a versioned header, ordered step rows of three kinds
 * (trigger, condition, action), and a run trace that records every step. Actions
 * reuse the automation executor's vocabulary, so a workflow can do nothing a rule
 * could not — it can just do more of it, in order, with history.
 *
 * Deliveries of outbound webhooks keep landing in `webhook_deliveries`; the new
 * endpoints table simply gives each workspace its own webhook subscriptions
 * instead of config-file-only ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workflows')) {
            Schema::create('workflows', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('app', 40);
                $table->string('subject_type', 40);
                $table->string('name', 120);
                $table->string('description', 300)->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->string('status', 20)->default('draft');
                $table->boolean('is_active')->default(false);
                $table->foreignId('created_by_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->timestamps();

                $table->unique(['workspace_id', 'subject_type', 'name', 'version'], 'workflows_version_unique');
                $table->index(['workspace_id', 'subject_type', 'is_active'], 'workflows_lookup_index');
            });
        }

        if (! Schema::hasTable('workflow_steps')) {
            Schema::create('workflow_steps', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workflow_id')->constrained('workflows')->cascadeOnDelete();
                $table->string('step_type', 12)->default('action');
                $table->unsignedInteger('position')->default(0);
                $table->string('name', 80)->nullable();
                $table->json('config')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['workflow_id', 'step_type', 'position'], 'workflow_steps_order_index');
            });
        }

        if (! Schema::hasTable('workflow_runs')) {
            Schema::create('workflow_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->foreignId('workflow_id')->constrained('workflows')->cascadeOnDelete();
                $table->string('subject_type', 40);
                $table->unsignedBigInteger('subject_id');
                $table->string('fingerprint', 64)->nullable();
                $table->string('status', 20)->default('running');
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->string('error', 500)->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'workflow_id', 'subject_type', 'subject_id'], 'workflow_runs_subject_index');
                $table->index('fingerprint', 'workflow_runs_fingerprint_index');
            });
        }

        if (! Schema::hasTable('workflow_run_logs')) {
            Schema::create('workflow_run_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('run_id')->constrained('workflow_runs')->cascadeOnDelete();
                $table->foreignId('step_id')->nullable()->constrained('workflow_steps')->nullOnDelete();
                $table->string('step_type', 12)->nullable();
                $table->string('outcome', 20);
                $table->string('detail', 500)->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        if (! Schema::hasTable('approvals')) {
            Schema::create('approvals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('app', 40);
                $table->string('subject_type', 40);
                $table->unsignedBigInteger('subject_id');
                $table->string('title', 200);
                $table->foreignId('requested_by_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->string('status', 20)->default('pending');
                $table->unsignedBigInteger('current_step_id')->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'app', 'subject_type', 'subject_id'], 'approvals_subject_index');
                $table->index(['workspace_id', 'status'], 'approvals_status_index');
            });
        }

        if (! Schema::hasTable('approval_steps')) {
            Schema::create('approval_steps', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('approval_id')->constrained('approvals')->cascadeOnDelete();
                $table->unsignedInteger('position')->default(1);
                $table->foreignId('approver_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->string('min_role', 20)->nullable();
                $table->string('status', 20)->default('waiting');
                $table->foreignId('decided_by_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamps();

                $table->index(['approval_id', 'position'], 'approval_steps_order_index');
            });
        }

        if (! Schema::hasTable('approval_actions')) {
            Schema::create('approval_actions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('approval_id')->constrained('approvals')->cascadeOnDelete();
                $table->foreignId('step_id')->nullable()->constrained('approval_steps')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 20);
                $table->string('note', 500)->nullable();
                $table->timestamp('acted_at')->useCurrent();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        if (! Schema::hasTable('scheduled_tasks')) {
            Schema::create('scheduled_tasks', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('app', 40)->nullable();
                $table->string('name', 120);
                $table->string('frequency', 20)->default('daily');
                $table->string('cron_expression', 40)->nullable();
                $table->string('command', 160)->nullable();
                $table->json('payload')->nullable();
                $table->string('timezone', 64)->nullable();
                $table->timestamp('next_run_at')->nullable();
                $table->timestamp('last_run_at')->nullable();
                $table->string('last_status', 20)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['workspace_id', 'is_active', 'next_run_at'], 'scheduled_tasks_due_index');
            });
        }

        if (! Schema::hasTable('webhook_endpoints')) {
            Schema::create('webhook_endpoints', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('url', 500);
                $table->string('secret_hash', 64);
                $table->json('events')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['workspace_id', 'is_active'], 'webhook_endpoints_active_index');
            });
        }

        if (Schema::hasTable('webhook_deliveries') && ! Schema::hasColumn('webhook_deliveries', 'endpoint_id')) {
            Schema::table('webhook_deliveries', function (Blueprint $table): void {
                $table->foreignId('endpoint_id')->nullable()->constrained('webhook_endpoints')->nullOnDelete();
                $table->unsignedBigInteger('workspace_id')->nullable();

                $table->index('endpoint_id', 'webhook_deliveries_endpoint_index');
                $table->index('workspace_id', 'webhook_deliveries_workspace_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('webhook_deliveries') && Schema::hasColumn('webhook_deliveries', 'endpoint_id')) {
            Schema::table('webhook_deliveries', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('endpoint_id');
                $table->dropIndex('webhook_deliveries_workspace_index');
                $table->dropColumn('workspace_id');
            });
        }

        Schema::dropIfExists('webhook_endpoints');
        Schema::dropIfExists('scheduled_tasks');
        Schema::dropIfExists('approval_actions');
        Schema::dropIfExists('approval_steps');
        Schema::dropIfExists('approvals');
        Schema::dropIfExists('workflow_run_logs');
        Schema::dropIfExists('workflow_runs');
        Schema::dropIfExists('workflow_steps');
        Schema::dropIfExists('workflows');
    }
};
