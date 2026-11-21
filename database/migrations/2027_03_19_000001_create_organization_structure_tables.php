<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The organization structure layer of the Enterprise Business Suite.
 *
 * The tenant itself stays `suite_workspaces` (see docs/ebs/PLATFORM_MAP.md) — these
 * tables are the dimensions *inside* one organization: where seats sit (branch),
 * how work groups nest (department, team) and who is employed (employee profile).
 * Everything here is optional metadata: a suite record that ignores branches keeps
 * working, because every structural column is nullable and no query is required to
 * filter by it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_branches')) {
            Schema::create('organization_branches', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('name', 160);
                $table->string('code', 40)->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('email', 160)->nullable();
                $table->string('address', 300)->nullable();
                $table->string('city', 120)->nullable();
                $table->string('timezone', 64)->nullable();
                $table->boolean('is_headquarters')->default(false);
                $table->string('status', 20)->default('active');
                $table->timestamps();

                $table->unique(['workspace_id', 'code'], 'organization_branches_code_unique');
                $table->index(['workspace_id', 'status'], 'organization_branches_status_index');
            });
        }

        if (! Schema::hasTable('organization_departments')) {
            Schema::create('organization_departments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('organization_branches')->nullOnDelete();
                $table->foreignId('parent_department_id')->nullable()->constrained('organization_departments')->nullOnDelete();
                $table->string('name', 160);
                $table->string('code', 40)->nullable();
                $table->string('description', 500)->nullable();
                $table->foreignId('head_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->string('status', 20)->default('active');
                $table->timestamps();

                $table->unique(['workspace_id', 'code'], 'organization_departments_code_unique');
                $table->index(['workspace_id', 'status'], 'organization_departments_status_index');
                $table->index(['workspace_id', 'branch_id'], 'organization_departments_branch_index');
                $table->index('parent_department_id', 'organization_departments_parent_index');
            });
        }

        if (! Schema::hasTable('organization_teams')) {
            Schema::create('organization_teams', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('organization_departments')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('organization_branches')->nullOnDelete();
                $table->string('name', 160);
                $table->string('code', 40)->nullable();
                $table->string('description', 500)->nullable();
                $table->foreignId('lead_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->string('status', 20)->default('active');
                $table->timestamps();

                $table->unique(['workspace_id', 'code'], 'organization_teams_code_unique');
                $table->index(['workspace_id', 'status'], 'organization_teams_status_index');
                $table->index(['workspace_id', 'department_id'], 'organization_teams_department_index');
            });
        }

        if (! Schema::hasTable('organization_team_members')) {
            Schema::create('organization_team_members', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('team_id')->constrained('organization_teams')->cascadeOnDelete();
                $table->foreignId('member_id')->constrained('suite_members')->cascadeOnDelete();
                $table->string('role', 20)->default('member');
                $table->timestamp('joined_at')->nullable();
                $table->timestamps();

                $table->unique(['team_id', 'member_id'], 'organization_team_members_pair_unique');
                $table->index('member_id', 'organization_team_members_member_index');
            });
        }

        if (! Schema::hasTable('employee_profiles')) {
            Schema::create('employee_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('employee_code', 40)->nullable();
                $table->string('job_title', 120)->nullable();
                $table->foreignId('department_id')->nullable()->constrained('organization_departments')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('organization_branches')->nullOnDelete();
                $table->foreignId('reports_to_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->string('employment_type', 20)->default('full_time');
                $table->date('hired_at')->nullable();
                $table->string('status', 20)->default('active');
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'user_id'], 'employee_profiles_pair_unique');
                $table->unique(['workspace_id', 'employee_code'], 'employee_profiles_code_unique');
                $table->index(['workspace_id', 'status'], 'employee_profiles_status_index');
            });
        }

        if (Schema::hasTable('suite_members') && ! Schema::hasColumn('suite_members', 'branch_id')) {
            Schema::table('suite_members', function (Blueprint $table): void {
                $table->foreignId('branch_id')->nullable()->constrained('organization_branches')->nullOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('organization_departments')->nullOnDelete();
                $table->string('employee_code', 40)->nullable();

                $table->index(['workspace_id', 'branch_id'], 'suite_members_branch_index');
                $table->index(['workspace_id', 'department_id'], 'suite_members_department_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('suite_members') && Schema::hasColumn('suite_members', 'branch_id')) {
            Schema::table('suite_members', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('branch_id');
                $table->dropConstrainedForeignId('department_id');
                $table->dropColumn('employee_code');
            });
        }

        Schema::dropIfExists('employee_profiles');
        Schema::dropIfExists('organization_team_members');
        Schema::dropIfExists('organization_teams');
        Schema::dropIfExists('organization_departments');
        Schema::dropIfExists('organization_branches');
    }
};
