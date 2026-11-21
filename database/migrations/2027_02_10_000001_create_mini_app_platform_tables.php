<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mini app manifests are the code-side authority; these tables are the
     * projection the launcher, the interop broker and the admin console read.
     */
    public function up(): void
    {
        if (Schema::hasTable('mini_apps')) {
            Schema::table('mini_apps', function (Blueprint $table): void {
                if (! Schema::hasColumn('mini_apps', 'module')) {
                    $table->string('module', 60)->nullable()->after('description');
                }

                if (! Schema::hasColumn('mini_apps', 'version')) {
                    $table->string('version', 20)->nullable()->after('module');
                }

                if (! Schema::hasColumn('mini_apps', 'capabilities')) {
                    $table->json('capabilities')->nullable()->after('position');
                }

                if (! Schema::hasColumn('mini_apps', 'links')) {
                    $table->json('links')->nullable()->after('capabilities');
                }

                if (! Schema::hasColumn('mini_apps', 'entities')) {
                    $table->json('entities')->nullable()->after('links');
                }

                if (! Schema::hasColumn('mini_apps', 'related_apps')) {
                    $table->json('related_apps')->nullable()->after('entities');
                }

                if (! Schema::hasColumn('mini_apps', 'status_provider')) {
                    $table->string('status_provider', 180)->nullable()->after('related_apps');
                }

                if (! Schema::hasColumn('mini_apps', 'financial')) {
                    $table->boolean('financial')->default(false)->after('status_provider');
                }

                if (! Schema::hasColumn('mini_apps', 'synced_at')) {
                    $table->timestamp('synced_at')->nullable()->after('financial');
                }

                $table->index('module', 'mini_apps_module_index');
            });
        }

        Schema::create('mini_app_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('consumer_slug', 60)->default('*');
            $table->string('provider_slug', 60)->nullable();
            $table->string('capability', 120);
            $table->string('status', 20)->default('active');
            $table->string('note', 255)->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->unsignedBigInteger('paused_by')->nullable();
            $table->timestamps();

            $table->unique(['consumer_slug', 'capability'], 'mini_app_conn_consumer_cap_unique');
            $table->index(['capability', 'status'], 'mini_app_conn_cap_status_index');
        });

        Schema::create('mini_app_intents', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('consumer_slug', 60)->nullable();
            $table->string('provider_slug', 60)->nullable();
            $table->string('capability', 120);
            $table->json('payload')->nullable();
            $table->string('idempotency_key', 120)->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->string('status', 16);
            $table->string('message')->nullable();
            $table->json('result')->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('request_id', 64)->nullable();
            $table->boolean('financial')->default(false);
            $table->timestamps();

            $table->index(['capability', 'status'], 'mini_app_intent_cap_status_index');
            $table->index(['user_id', 'created_at'], 'mini_app_intent_user_created_index');
            $table->index(['provider_slug', 'created_at'], 'mini_app_intent_prov_created_index');
            $table->unique('idempotency_key', 'mini_app_intent_idempotency_unique');
        });

        Schema::create('mini_app_event_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40);
            $table->string('event', 120);
            $table->string('publisher_slug', 60)->nullable();
            $table->string('listener_slug', 60)->nullable();
            $table->string('listener', 120);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->json('payload')->nullable();
            $table->string('status', 16);
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();

            $table->index(['event', 'status'], 'mini_app_event_status_index');
            $table->index('reference', 'mini_app_event_reference_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mini_app_event_logs');
        Schema::dropIfExists('mini_app_intents');
        Schema::dropIfExists('mini_app_connections');

        if (! Schema::hasTable('mini_apps')) {
            return;
        }

        Schema::table('mini_apps', function (Blueprint $table): void {
            $table->dropIndex('mini_apps_module_index');
        });

        Schema::table('mini_apps', function (Blueprint $table): void {
            foreach (['module', 'version', 'capabilities', 'links', 'entities', 'related_apps', 'status_provider', 'financial', 'synced_at'] as $column) {
                if (Schema::hasColumn('mini_apps', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
