<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The granular authorization layer that refines the five-tier seat baseline.
 *
 * Seat roles (`suite_members.role` + per-app overrides) stay the fast path a
 * controller checks first. These tables refine what a specific workspace grants:
 * a permission catalogue seeded from code, per-workspace grants per role, per-seat
 * overrides that may deny, per-subject-type capability floors, field visibility,
 * and ordered access policies. Deny beats grant; an explicit grant can raise a
 * seat above its tier but never above owner, because ownership belongs to the
 * workspace, not to a permission row (the same rule `BusinessMember` enforces).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suite_permissions')) {
            Schema::create('suite_permissions', function (Blueprint $table): void {
                $table->id();
                $table->string('app', 40);
                $table->string('key', 80);
                $table->string('label', 120);
                $table->string('description', 300)->nullable();
                $table->boolean('is_system')->default(true);
                $table->timestamps();

                $table->unique(['app', 'key'], 'suite_permissions_key_unique');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_role_permissions')) {
            Schema::connection('business')->create('suite_role_permissions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('app', 40);
                $table->string('role', 20);
                $table->unsignedBigInteger('permission_id');
                $table->unsignedBigInteger('granted_by_member_id')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'app', 'role', 'permission_id'], 'suite_role_permissions_pair_unique');
                $table->index('permission_id', 'suite_role_permissions_permission_index');
                $table->index('granted_by_member_id');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_user_permissions')) {
            Schema::connection('business')->create('suite_user_permissions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->unsignedBigInteger('member_id');
                $table->unsignedBigInteger('permission_id');
                $table->string('effect', 10)->default('allow');
                $table->unsignedBigInteger('granted_by_member_id')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'member_id', 'permission_id'], 'suite_user_permissions_pair_unique');
                $table->index('granted_by_member_id');
                $table->index('permission_id');
                $table->index('member_id');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_module_permissions')) {
            Schema::connection('business')->create('suite_module_permissions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('app', 40);
                $table->string('subject_type', 40);
                $table->string('action', 30);
                $table->string('min_role', 20)->default('viewer');
                $table->timestamps();

                $table->unique(['workspace_id', 'app', 'subject_type', 'action'], 'suite_module_permissions_pair_unique');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_field_permissions')) {
            Schema::connection('business')->create('suite_field_permissions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('app', 40);
                $table->string('subject_type', 40);
                $table->string('field', 60);
                $table->string('rule', 10)->default('hidden');
                $table->string('min_role', 20)->default('manager');
                $table->timestamps();

                $table->unique(['workspace_id', 'app', 'subject_type', 'field'], 'suite_field_permissions_pair_unique');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_access_policies')) {
            Schema::connection('business')->create('suite_access_policies', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('app', 40)->nullable();
                $table->string('subject_type', 40)->nullable();
                $table->string('name', 120);
                $table->string('effect', 10)->default('deny');
                $table->json('conditions')->nullable();
                $table->unsignedInteger('priority')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['workspace_id', 'is_active', 'priority'], 'suite_access_policies_lookup_index');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('suite_access_policies');
        Schema::connection('business')->dropIfExists('suite_field_permissions');
        Schema::connection('business')->dropIfExists('suite_module_permissions');
        Schema::connection('business')->dropIfExists('suite_user_permissions');
        Schema::connection('business')->dropIfExists('suite_role_permissions');
        Schema::dropIfExists('suite_permissions');
    }
};
