<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The delivery half of the mini app platform.
     *
     * Manifests stay the authority for what a mini app *is*; these tables carry what
     * a phone has to fetch to run it. A release is an immutable artifact row: once a
     * bundle is signed, changing its bytes would break the signature, so a fix is
     * always a new version rather than an edit.
     */
    public function up(): void
    {
        Schema::create('mini_app_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60);
            $table->string('version', 32);

            // native ships inside the app binary, sdui is a JSON page spec the
            // kernel's renderer interprets, web is an HTML/JS bundle in a WebView.
            $table->string('tier', 12)->default('web');
            $table->string('channel', 16)->default('stable');

            $table->string('artifact_path', 255)->nullable();
            $table->unsignedBigInteger('artifact_bytes')->default(0);
            $table->string('sha256', 64)->nullable();

            // Ed25519 over the artifact bytes. The phone refuses a bundle whose
            // signature does not match, which is what makes an unsigned mirror
            // useless even if a request is redirected to it.
            $table->string('signature', 160)->nullable();
            $table->string('signing_key_id', 40)->nullable();

            $table->json('manifest')->nullable();
            $table->json('capabilities')->nullable();

            $table->string('min_host_version', 20)->nullable();
            $table->unsignedTinyInteger('rollout_percent')->default(100);
            $table->json('constraints')->nullable();

            $table->string('status', 16)->default('draft');
            $table->string('notes', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamps();

            $table->unique(['slug', 'version', 'channel'], 'mini_app_release_slug_version_unique');
            $table->index(['slug', 'status', 'channel'], 'mini_app_release_lookup_index');
            $table->index(['tier', 'status'], 'mini_app_release_tier_index');
        });

        // What each phone actually has, so the catalog can answer "update available"
        // instead of shipping every bundle to every device on every launch.
        Schema::create('mini_app_installs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 60);
            $table->string('version', 32)->nullable();
            $table->string('channel', 16)->default('stable');
            $table->string('tier', 12)->nullable();
            $table->string('platform', 20)->nullable();
            $table->string('host_version', 20)->nullable();
            $table->string('device', 120)->nullable();
            $table->string('status', 16)->default('installed');
            $table->unsignedBigInteger('artifact_bytes')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'slug'], 'mini_app_install_user_slug_unique');
            $table->index(['slug', 'version'], 'mini_app_install_slug_version_index');
            $table->index(['status', 'last_seen_at'], 'mini_app_install_status_seen_index');
        });

        if (Schema::hasTable('mini_apps') && ! Schema::hasColumn('mini_apps', 'delivery')) {
            Schema::table('mini_apps', function (Blueprint $table): void {
                $table->string('delivery', 12)->default('native')->after('version');
                $table->boolean('downloadable')->default(false)->after('delivery');
                $table->string('min_host_version', 20)->nullable()->after('downloadable');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mini_app_installs');
        Schema::dropIfExists('mini_app_releases');

        if (! Schema::hasTable('mini_apps')) {
            return;
        }

        Schema::table('mini_apps', function (Blueprint $table): void {
            foreach (['min_host_version', 'downloadable', 'delivery'] as $column) {
                if (Schema::hasColumn('mini_apps', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
