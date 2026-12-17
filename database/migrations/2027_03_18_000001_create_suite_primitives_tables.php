<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The platform layer the four suite apps share, so they stop being four
 * databases wearing one launcher.
 *
 * Everything here is keyed by a *subject* rather than by an app: a file, a tag,
 * a custom field value and an automation all point at the same pair of columns
 * (subject_type, subject_id) whose tokens SuiteSubjects defines. That is what
 * lets Books attach a receipt, Desk attach a screenshot and the Help Center
 * attach a diagram without each app inventing its own table — and what lets one
 * automation rule reach across an app boundary.
 *
 * Tenant scoping is deliberate and repeated: `workspace_id` is stored on every
 * row, including the join tables, even though it is reachable through the
 * parent. A suite query filters on it before it filters on anything else, and a
 * join table that carried only the two keys would have to reach through the tag
 * to know whose tag it was — one indirection too many for a rule this load-
 * bearing. Rows cascade with the workspace, so deleting a shop deletes its
 * whole platform layer with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('suite_attachments')) {
            return;
        }

        /*
         * Files. The disk path is owned here and never handed to a client: a
         * download re-checks the workspace and the role floor every time, so a
         * leaked URL is not a leaked document.
         */
        Schema::connection('business')->create('suite_attachments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->string('disk', 40)->default('local');
            $table->string('path', 500);
            $table->string('name', 180);
            $table->string('kind', 20)->default('document');
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('uploaded_by_member_id')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'subject_type', 'subject_id'], 'suite_attachments_subject_index');
            $table->index(['subject_type', 'subject_id'], 'suite_attachments_subject_ref_index');
            $table->index('uploaded_by_member_id');
        });

        /*
         * Custom fields: the columns a shop needs that no release shipped with.
         * They are defined per app and per subject, so a Desk field never
         * appears on a Books form.
         */
        Schema::connection('business')->create('suite_custom_fields', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('app', 40);
            $table->string('subject_type', 40);
            $table->string('key', 60);
            $table->string('label', 120);
            $table->string('type', 20)->default('text');
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['workspace_id', 'subject_type', 'key'], 'suite_custom_fields_key_unique');
            $table->index(['workspace_id', 'subject_type', 'is_active'], 'suite_custom_fields_lookup_index');
        });

        Schema::connection('business')->create('suite_custom_values', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('custom_field_id')->constrained('suite_custom_fields')->cascadeOnDelete();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->string('value', 2000)->nullable();
            $table->timestamps();

            $table->unique(['custom_field_id', 'subject_type', 'subject_id'], 'suite_custom_values_row_unique');
            $table->index(['workspace_id', 'subject_type', 'subject_id'], 'suite_custom_values_subject_index');
        });

        Schema::connection('business')->create('suite_tags', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('app', 40)->nullable();
            $table->string('name', 60);
            $table->string('slug', 80);
            $table->timestamps();

            $table->unique(['workspace_id', 'slug'], 'suite_tags_slug_unique');
        });

        Schema::connection('business')->create('suite_taggings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('tag_id')->constrained('suite_tags')->cascadeOnDelete();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('tagged_by_member_id')->nullable();
            $table->timestamps();

            $table->unique(['tag_id', 'subject_type', 'subject_id'], 'suite_taggings_row_unique');
            $table->index(['workspace_id', 'subject_type', 'subject_id'], 'suite_taggings_subject_index');
            $table->index('tagged_by_member_id');
        });

        /*
         * Saved views: a filter a person set up once instead of retyping every
         * morning. It stores the query, never the rows, so it cannot go stale.
         */
        Schema::connection('business')->create('suite_views', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('app', 40);
            $table->string('subject_type', 40);
            $table->string('name', 80);
            $table->json('filters')->nullable();
            $table->string('sort_by', 40)->nullable();
            $table->string('sort_dir', 4)->default('desc');
            $table->boolean('is_shared')->default(false);
            $table->unsignedBigInteger('owner_member_id')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'subject_type', 'name'], 'suite_views_name_unique');
            $table->index(['workspace_id', 'subject_type'], 'suite_views_subject_index');
            $table->index('owner_member_id');
        });

        /*
         * Automation: a trigger, a few conditions, a few actions. Rules are
         * evaluated on demand by the app that owns the subject, never by a
         * model event, so a rule cannot fire inside a transaction that is about
         * to roll back.
         */
        Schema::connection('business')->create('suite_automations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('app', 40);
            $table->string('subject_type', 40);
            $table->string('name', 80);
            $table->string('trigger', 40);
            $table->json('conditions')->nullable();
            $table->json('actions')->nullable();
            $table->boolean('once_per_record')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'subject_type', 'name'], 'suite_automations_name_unique');
            $table->index(['subject_type', 'trigger', 'is_active'], 'suite_automations_trigger_index');
        });

        /*
         * The audit trail of the rules: what fired, what changed, and what was
         * refused. Without it an automation is a rumour.
         */
        Schema::connection('business')->create('suite_automation_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('automation_id')->constrained('suite_automations')->cascadeOnDelete();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->string('outcome', 20);
            $table->string('detail', 500)->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'automation_id'], 'suite_automation_runs_rule_index');
            $table->index(['subject_type', 'subject_id'], 'suite_automation_runs_subject_index');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('suite_automation_runs');
        Schema::connection('business')->dropIfExists('suite_automations');
        Schema::connection('business')->dropIfExists('suite_views');
        Schema::connection('business')->dropIfExists('suite_taggings');
        Schema::connection('business')->dropIfExists('suite_tags');
        Schema::connection('business')->dropIfExists('suite_custom_values');
        Schema::connection('business')->dropIfExists('suite_custom_fields');
        Schema::connection('business')->dropIfExists('suite_attachments');
    }
};
