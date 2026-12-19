<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The paid cloud locker: bytes a member keeps on the platform, the entitlements
 * that raise their allowance, and a cached reading of what they actually hold.
 *
 * `cloud_files` counts bytes to the platform, not to the phone. A member who saves
 * a chat photo into their cloud has asked for a second copy that survives the
 * handset, so the row owns its own path on a private disk; the message it came from
 * keeps its own. `source`/`source_type`/`source_id` say where a copy began, which is
 * what makes a save idempotent and what lets the locker explain itself
 * ("from a message", "from a scan") instead of showing a pile of unnamed files.
 *
 * Quota is a period, not a permanent purchase, because disk is rented every month:
 * `cloud_subscriptions` carries gigabytes bought for a window, and the free
 * allowance is a floor under it rather than a row. A lapsed window therefore shrinks
 * the allowance while the bytes stay — which is what `status = locked` and
 * `purged_at` exist for, and why nothing here deletes a file on its own.
 *
 * `cloud_usage` is a reading, never a source of truth: it caches the per-source sums
 * so a launcher badge does not run five aggregate queries, and `cloud:reconcile`
 * rewrites it from the rows themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->foreignId('parent_id')->nullable()->constrained('cloud_folders')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'parent_id', 'name'], 'cloud_folders_name_unique');
            $table->index(['user_id', 'is_active']);
        });

        Schema::create('cloud_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('cloud_folders')->nullOnDelete();
            $table->string('name', 180);

            // The path is never serialised to a client. A download re-checks the
            // owner every time, so a leaked URL is not a leaked file.
            $table->string('disk', 40)->default('local');
            $table->string('path', 320);
            $table->string('mime', 120)->nullable();
            $table->string('kind', 16)->default('document');
            $table->unsignedBigInteger('bytes')->default(0);

            // Integrity and a human explanation, not a dedupe key: two copies of the
            // same bytes are two copies of rent, and the locker says so honestly.
            $table->string('sha256', 64)->nullable();
            $table->string('source', 24)->default('upload');
            $table->string('source_type', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            // active -> trashed (member threw it away, restorable)
            //        -> locked (over allowance after a lapsed window, readable, not growable)
            //        -> purged (bytes gone, row kept so the loss is visible)
            $table->string('status', 12)->default('active');
            $table->boolean('is_favorite')->default(false);
            $table->timestamp('trashed_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->unsignedBigInteger('access_count')->default(0);
            $table->timestamp('last_access_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'id'], 'cloud_files_listing_index');
            $table->index(['user_id', 'folder_id'], 'cloud_files_folder_index');
            $table->index(['user_id', 'kind'], 'cloud_files_kind_index');
            $table->index(['source', 'source_type', 'source_id'], 'cloud_files_origin_index');
            $table->index(['user_id', 'bytes'], 'cloud_files_bytes_index');
        });

        /*
         * Tier packs are an optional shape of the same product: a plan row says
         * "5 GB for less than five single gigabytes". A linear purchase leaves
         * cloud_plan_id null and prices itself from the per-gigabyte rate, so the
         * two shapes share one subscription table and one renewal path.
         */
        Schema::create('cloud_plans', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 80);
            $table->string('description', 300)->nullable();
            $table->unsignedMediumInteger('gigabytes');
            $table->bigInteger('price_monthly')->default(0);
            $table->bigInteger('price_yearly')->nullable();
            $table->string('currency', 3)->default('ATT');
            $table->string('badge', 40)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'is_public', 'position'], 'cloud_plans_catalogue_index');
        });

        Schema::create('cloud_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('cloud_plan_id')->nullable()->constrained('cloud_plans')->nullOnDelete();
            $table->unsignedMediumInteger('gigabytes');
            $table->string('billing_cycle', 12)->default('monthly');
            $table->unsignedSmallInteger('period_days')->default(30);
            $table->bigInteger('price_paid')->default(0);
            $table->bigInteger('base_price')->default(0);
            $table->bigInteger('discount_amount')->default(0);
            $table->string('currency', 3)->default('ATT');
            $table->string('status', 16)->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            // A failed renewal keeps the bytes readable for a few days rather than
            // locking a member out over a transient wallet shortfall.
            $table->timestamp('grace_ends_at')->nullable();
            $table->boolean('auto_renew')->default(true);
            $table->boolean('is_trial')->default(false);
            $table->boolean('is_comped')->default(false);
            $table->timestamp('trial_ends_at')->nullable();
            $table->unsignedSmallInteger('renewal_count')->default(0);
            $table->unsignedTinyInteger('renewal_failures')->default(0);
            $table->unsignedTinyInteger('expiry_reminder_stage')->default(0);
            $table->foreignId('payment_id')->nullable();
            $table->foreignId('granted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('refunded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('renewed_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'ends_at'], 'cloud_subscriptions_current_index');
            $table->index(['status', 'auto_renew', 'ends_at'], 'cloud_subscriptions_renewal_index');
        });

        Schema::create('cloud_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('locker_bytes')->default(0);
            $table->unsignedBigInteger('docscan_bytes')->default(0);
            $table->unsignedBigInteger('grabit_bytes')->default(0);
            $table->unsignedBigInteger('chat_bytes')->default(0);
            $table->unsignedBigInteger('moment_bytes')->default(0);
            $table->unsignedBigInteger('voice_bytes')->default(0);
            $table->unsignedBigInteger('metered_bytes')->default(0);
            $table->unsignedBigInteger('quota_bytes')->default(0);
            // When the member first went past their allowance, which is what a grace
            // policy measures from. The alternative — re-deriving it from a
            // subscription's expiry — breaks the moment an admin lowers the free tier,
            // because then the overage has no date at all.
            $table->timestamp('over_since')->nullable();
            $table->timestamp('enforced_at')->nullable();
            // True when the reading covers every source the deployment meters, so a
            // caller can tell a cached figure from one that skipped a disabled source.
            $table->boolean('is_complete')->default(true);
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_usage');
        Schema::dropIfExists('cloud_subscriptions');
        Schema::dropIfExists('cloud_plans');
        Schema::dropIfExists('cloud_files');
        Schema::dropIfExists('cloud_folders');
    }
};
