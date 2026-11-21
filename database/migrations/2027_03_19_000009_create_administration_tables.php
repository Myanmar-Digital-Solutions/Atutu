<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * System administration: third-party connections, opt-in API logging, import and
 * export jobs, and retention policies.
 *
 * Secrets never sit in `config` for a workspace's own integrations; they are
 * encrypted columns the application decrypts only to place a call. The audit trail
 * stays `audit_logs` — these tables are operational state, not history.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('suite_workspaces')) {
            if (! Schema::hasColumn('suite_workspaces', 'legal_name')) {
                Schema::table('suite_workspaces', function (Blueprint $table): void {
                    $table->string('legal_name', 255)->nullable()->after('name');
                    $table->string('organization_code', 40)->nullable()->after('legal_name');
                    $table->foreignId('parent_workspace_id')->nullable()->constrained('suite_workspaces')->nullOnDelete();

                    $table->unique('organization_code', 'suite_workspaces_org_code_unique');
                    $table->index('parent_workspace_id', 'suite_workspaces_parent_index');
                });
            }
        }

        if (! Schema::hasTable('integrations')) {
            Schema::create('integrations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('provider', 60);
                $table->string('name', 120);
                $table->string('status', 20)->default('disconnected');
                $table->json('config')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->foreignId('connected_by_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->timestamps();

                $table->unique(['workspace_id', 'provider'], 'integrations_provider_unique');
            });
        }

        if (! Schema::hasTable('integration_credentials')) {
            Schema::create('integration_credentials', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('integration_id')->constrained('integrations')->cascadeOnDelete();
                $table->string('kind', 20)->default('api_key');
                $table->text('secret');
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('rotated_at')->nullable();
                $table->timestamps();

                $table->index('integration_id', 'integration_credentials_integration_index');
            });
        }

        if (! Schema::hasTable('api_logs')) {
            Schema::create('api_logs', function (Blueprint $table): void {
                $table->id();
                $table->string('request_id', 64);
                $table->string('method', 10);
                $table->string('path', 255);
                $table->string('route', 120)->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedBigInteger('workspace_id')->nullable();
                $table->unsignedSmallInteger('status_code')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index('request_id', 'api_logs_request_index');
                $table->index('created_at', 'api_logs_created_index');
                $table->index(['workspace_id', 'created_at'], 'api_logs_workspace_index');
            });
        }

        if (! Schema::hasTable('import_jobs')) {
            Schema::create('import_jobs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('app', 40)->nullable();
                $table->string('subject_type', 40);
                $table->string('file_disk', 40)->default('local');
                $table->string('file_path', 500);
                $table->string('status', 20)->default('pending');
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('processed_rows')->default(0);
                $table->unsignedInteger('failed_rows')->default(0);
                $table->json('error_report')->nullable();
                $table->foreignId('started_by_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'subject_type', 'status'], 'import_jobs_lookup_index');
            });
        }

        if (! Schema::hasTable('export_jobs')) {
            Schema::create('export_jobs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('app', 40)->nullable();
                $table->string('subject_type', 40);
                $table->string('format', 10)->default('csv');
                $table->json('filters')->nullable();
                $table->string('status', 20)->default('pending');
                $table->unsignedInteger('row_count')->default(0);
                $table->string('file_disk', 40)->default('local');
                $table->string('file_path', 500)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->foreignId('requested_by_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'subject_type', 'status'], 'export_jobs_lookup_index');
            });
        }

        if (! Schema::hasTable('data_retention_policies')) {
            Schema::create('data_retention_policies', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->nullable()->constrained('suite_workspaces')->nullOnDelete();
                $table->string('subject_type', 40);
                $table->unsignedInteger('retain_days');
                $table->string('action', 20)->default('purge');
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_run_at')->nullable();
                $table->timestamps();

                $table->index(['subject_type', 'is_active'], 'data_retention_policies_lookup_index');
                $table->index('workspace_id', 'data_retention_policies_workspace_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_retention_policies');
        Schema::dropIfExists('export_jobs');
        Schema::dropIfExists('import_jobs');
        Schema::dropIfExists('api_logs');
        Schema::dropIfExists('integration_credentials');
        Schema::dropIfExists('integrations');

        if (Schema::hasTable('suite_workspaces') && Schema::hasColumn('suite_workspaces', 'organization_code')) {
            Schema::table('suite_workspaces', function (Blueprint $table): void {
                $table->dropUnique('suite_workspaces_org_code_unique');
                $table->dropIndex('suite_workspaces_parent_index');
                $table->dropConstrainedForeignId('parent_workspace_id');
                $table->dropColumn(['legal_name', 'organization_code']);
            });
        }
    }
};
