<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            $table->unsignedInteger('trial_days')->default(0)->after('duration_days');
            $table->bigInteger('min_spend_for_discount')->default(0)->after('discount_percent');
            $table->bigInteger('max_discount_amount')->nullable()->after('min_spend_for_discount');
            $table->unsignedInteger('tier_level')->default(0)->after('max_discount_amount');
            $table->boolean('is_featured')->default(false)->after('is_active');

            $table->index(['is_featured', 'is_active', 'position'], 'membership_plans_featured_idx');
        });

        Schema::table('membership_subscriptions', function (Blueprint $table) {
            $table->boolean('auto_renew')->default(false)->after('cancelled_at');
            $table->unsignedInteger('renewal_count')->default(0)->after('auto_renew');
            $table->unsignedInteger('renewal_failures')->default(0)->after('renewal_count');
            $table->unsignedTinyInteger('expiry_reminder_stage')->default(0)->after('renewal_failures');
            $table->bigInteger('proration_credit')->default(0)->after('expiry_reminder_stage');
            $table->boolean('is_trial')->default(false)->after('proration_credit');
            $table->timestamp('trial_ends_at')->nullable()->after('is_trial');
            $table->timestamp('grace_ends_at')->nullable()->after('trial_ends_at');
            $table->boolean('is_comped')->default(false)->after('grace_ends_at');
            $table->timestamp('renewed_at')->nullable()->after('is_comped');
            $table->timestamp('refunded_at')->nullable()->after('renewed_at');

            $table->foreignId('switched_from_plan_id')
                ->nullable()
                ->after('refunded_at')
                ->constrained('membership_plans')
                ->nullOnDelete();
            $table->foreignId('granted_by_id')
                ->nullable()
                ->after('switched_from_plan_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('refunded_by_id')
                ->nullable()
                ->after('granted_by_id')
                ->constrained('users')
                ->nullOnDelete();

            $table->index(['auto_renew', 'status', 'ends_at'], 'membership_subs_renewal_due_idx');
        });
    }

    public function down(): void
    {
        Schema::table('membership_subscriptions', function (Blueprint $table) {
            $table->dropIndex('membership_subs_renewal_due_idx');
            $table->dropConstrainedForeignId('refunded_by_id');
            $table->dropConstrainedForeignId('granted_by_id');
            $table->dropConstrainedForeignId('switched_from_plan_id');
            $table->dropColumn([
                'auto_renew',
                'renewal_count',
                'renewal_failures',
                'expiry_reminder_stage',
                'proration_credit',
                'is_trial',
                'trial_ends_at',
                'grace_ends_at',
                'is_comped',
                'renewed_at',
                'refunded_at',
            ]);
        });

        Schema::table('membership_plans', function (Blueprint $table) {
            $table->dropIndex('membership_plans_featured_idx');
            $table->dropColumn([
                'trial_days',
                'min_spend_for_discount',
                'max_discount_amount',
                'tier_level',
                'is_featured',
            ]);
        });
    }
};
