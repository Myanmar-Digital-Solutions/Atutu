<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Application registry enablement: which organization may open which app.
 *
 * `mini_apps` already registers every app with its capabilities; what it cannot
 * say is whether a given workspace has that app switched on — that is a licensing
 * fact, not a code fact. `organization_applications` is the launcher's authority:
 * an app absent or disabled there never opens, whatever the code advertises.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('application_categories')) {
            Schema::create('application_categories', function (Blueprint $table): void {
                $table->id();
                $table->string('slug', 80)->unique();
                $table->string('name', 120);
                $table->string('description', 300)->nullable();
                $table->string('icon', 60)->nullable();
                $table->string('color', 9)->nullable();
                $table->unsignedInteger('position')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('application_modules')) {
            Schema::create('application_modules', function (Blueprint $table): void {
                $table->id();
                $table->string('app', 40);
                $table->string('key', 80);
                $table->string('name', 120);
                $table->string('description', 300)->nullable();
                $table->boolean('is_core')->default(false);
                $table->unsignedInteger('position')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['app', 'key'], 'application_modules_key_unique');
            });
        }

        if (Schema::hasTable('mini_apps') && ! Schema::hasColumn('mini_apps', 'application_category_id')) {
            Schema::table('mini_apps', function (Blueprint $table): void {
                $table->foreignId('application_category_id')->nullable()->constrained('application_categories')->nullOnDelete();
                $table->index('application_category_id', 'mini_apps_category_index');
            });
        }

        if (! Schema::connection('business')->hasTable('organization_applications')) {
            Schema::connection('business')->create('organization_applications', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('app', 40);
                $table->string('status', 20)->default('enabled');
                $table->timestamp('enabled_at')->nullable();
                $table->timestamp('disabled_at')->nullable();
                $table->unsignedBigInteger('changed_by_member_id')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'app'], 'organization_applications_pair_unique');
                $table->index(['workspace_id', 'status'], 'organization_applications_status_index');
                $table->index('changed_by_member_id');
            });
        }

        if (! Schema::connection('business')->hasTable('application_favorites')) {
            Schema::connection('business')->create('application_favorites', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->unsignedBigInteger('user_id');
                $table->string('app', 40);
                $table->timestamps();

                $table->unique(['workspace_id', 'user_id', 'app'], 'application_favorites_pair_unique');
                $table->index('user_id');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('application_favorites');
        Schema::connection('business')->dropIfExists('organization_applications');

        if (Schema::hasTable('mini_apps') && Schema::hasColumn('mini_apps', 'application_category_id')) {
            Schema::table('mini_apps', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('application_category_id');
            });
        }

        Schema::dropIfExists('application_modules');
        Schema::dropIfExists('application_categories');
    }
};
