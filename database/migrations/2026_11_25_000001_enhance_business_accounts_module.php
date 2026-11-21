<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->boolean('auto_renew')->default(true);
            $table->unsignedInteger('renewal_count')->default(0);
            $table->unsignedInteger('renewal_failures')->default(0);
            $table->unsignedTinyInteger('expiry_reminder_stage')->default(0);
            $table->bigInteger('proration_credit')->default(0);
            $table->foreignId('renewed_from_id')
                ->nullable()
                ->constrained('business_subscriptions')
                ->nullOnDelete();
            $table->timestamp('renewed_at')->nullable();

            $table->index(['auto_renew', 'status', 'ends_at'], 'business_subs_renewal_due_idx');
        });

        Schema::table('business_addon_purchases', function (Blueprint $table) {
            $table->boolean('auto_renew')->default(true);
            $table->unsignedInteger('renewal_count')->default(0);
            $table->unsignedInteger('renewal_failures')->default(0);
            $table->unsignedTinyInteger('expiry_reminder_stage')->default(0);
            $table->timestamp('renewed_at')->nullable();

            $table->index(['auto_renew', 'status', 'ends_at'], 'business_addons_renewal_due_idx');
        });

        Schema::table('business_broadcasts', function (Blueprint $table) {
            $table->string('audience', 20)->default('customers');
            $table->string('status', 20)->default('sent');
            $table->json('filters')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('failure_reason', 255)->nullable();

            $table->index(['status', 'scheduled_for'], 'business_broadcasts_dispatch_idx');
            $table->index(['vendor_id', 'status'], 'business_broadcasts_vendor_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('business_broadcasts', function (Blueprint $table) {
            $table->dropIndex('business_broadcasts_dispatch_idx');
            $table->dropIndex('business_broadcasts_vendor_status_idx');
            $table->dropColumn([
                'audience',
                'status',
                'filters',
                'scheduled_for',
                'cancelled_at',
                'failure_reason',
            ]);
        });

        Schema::table('business_addon_purchases', function (Blueprint $table) {
            $table->dropIndex('business_addons_renewal_due_idx');
            $table->dropColumn([
                'auto_renew',
                'renewal_count',
                'renewal_failures',
                'expiry_reminder_stage',
                'renewed_at',
            ]);
        });

        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->dropIndex('business_subs_renewal_due_idx');
            $table->dropConstrainedForeignId('renewed_from_id');
            $table->dropColumn([
                'auto_renew',
                'renewal_count',
                'renewal_failures',
                'expiry_reminder_stage',
                'proration_credit',
                'renewed_at',
            ]);
        });
    }
};
