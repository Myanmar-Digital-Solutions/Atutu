<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organization licensing: which plan an organization holds and what it includes.
 *
 * This is a deliberately separate catalogue from `business_plans` (seller directory
 * perks, vendor-scoped) and `membership_plans` (Mingalarpar consumer tiers): a suite
 * plan bundles *applications*, not products or perks. Money still settles through the
 * Wallet ledger — the platform's money authority — so a billing invoice here is a
 * commercial document; the settlement posts to the ledger and is never re-derived here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suite_plans')) {
            Schema::create('suite_plans', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120);
                $table->string('slug', 140)->unique();
                $table->string('description', 500)->nullable();
                $table->bigInteger('price')->default(0);
                $table->string('currency', 3)->default('MMK');
                $table->string('billing_period', 20)->default('monthly');
                $table->unsignedInteger('seat_limit')->nullable();
                $table->boolean('is_public')->default(true);
                $table->unsignedInteger('position')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['is_active', 'position'], 'suite_plans_active_index');
            });
        }

        if (! Schema::hasTable('suite_plan_features')) {
            Schema::create('suite_plan_features', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('plan_id')->constrained('suite_plans')->cascadeOnDelete();
                $table->string('app', 40);
                $table->string('key', 60);
                $table->string('value', 120)->nullable();
                $table->bigInteger('value_numeric')->nullable();
                $table->timestamps();

                $table->unique(['plan_id', 'app', 'key'], 'suite_plan_features_pair_unique');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_subscriptions')) {
            Schema::connection('business')->create('suite_subscriptions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->unsignedBigInteger('suite_plan_id');
                $table->string('status', 20)->default('active');
                $table->timestamp('current_period_start')->nullable();
                $table->timestamp('current_period_end')->nullable();
                $table->timestamp('trial_ends_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->bigInteger('price_paid')->default(0);
                $table->string('currency', 3)->default('MMK');
                $table->timestamps();

                $table->index(['workspace_id', 'status'], 'suite_subscriptions_status_index');
                $table->index(['status', 'current_period_end'], 'suite_subscriptions_renewal_index');
                $table->index('payment_id');
                $table->index('suite_plan_id');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_subscription_items')) {
            Schema::connection('business')->create('suite_subscription_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('subscription_id')->constrained('suite_subscriptions')->cascadeOnDelete();
                $table->string('kind', 20)->default('addon_app');
                $table->string('app', 40)->nullable();
                $table->unsignedInteger('quantity')->default(1);
                $table->bigInteger('price')->default(0);
                $table->string('currency', 3)->default('MMK');
                $table->timestamps();

                $table->index(['subscription_id', 'kind'], 'suite_subscription_items_kind_index');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_billing_invoices')) {
            Schema::connection('business')->create('suite_billing_invoices', function (Blueprint $table): void {
                $table->id();
                $table->string('number', 40)->unique();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('subscription_id')->nullable()->constrained('suite_subscriptions')->nullOnDelete();
                $table->string('status', 20)->default('draft');
                $table->date('period_start')->nullable();
                $table->date('period_end')->nullable();
                $table->date('issue_date');
                $table->date('due_date')->nullable();
                $table->string('currency', 3)->default('MMK');
                $table->bigInteger('subtotal')->default(0);
                $table->bigInteger('tax_total')->default(0);
                $table->bigInteger('total')->default(0);
                $table->bigInteger('amount_paid')->default(0);
                $table->timestamp('paid_at')->nullable();
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->timestamp('voided_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'status'], 'suite_billing_invoices_status_index');
                $table->index(['status', 'due_date'], 'suite_billing_invoices_due_index');
                $table->index('payment_id');
            });
        }

        if (! Schema::connection('business')->hasTable('suite_billing_invoice_items')) {
            Schema::connection('business')->create('suite_billing_invoice_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('billing_invoice_id')->constrained('suite_billing_invoices')->cascadeOnDelete();
                $table->string('description', 200);
                $table->unsignedInteger('quantity')->default(1);
                $table->bigInteger('unit_price')->default(0);
                $table->bigInteger('amount')->default(0);
                $table->timestamps();

                $table->index('billing_invoice_id', 'suite_billing_invoice_items_invoice_index');
            });
        }

        if (! Schema::connection('business')->hasTable('usage_records')) {
            Schema::connection('business')->create('usage_records', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('app', 40);
                $table->string('key', 60);
                $table->date('period_start');
                $table->date('period_end');
                $table->bigInteger('quantity')->default(0);
                $table->timestamps();

                $table->unique(['workspace_id', 'app', 'key', 'period_start'], 'usage_records_period_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('usage_records');
        Schema::connection('business')->dropIfExists('suite_billing_invoice_items');
        Schema::connection('business')->dropIfExists('suite_billing_invoices');
        Schema::connection('business')->dropIfExists('suite_subscription_items');
        Schema::connection('business')->dropIfExists('suite_subscriptions');
        Schema::dropIfExists('suite_plan_features');
        Schema::dropIfExists('suite_plans');
    }
};
