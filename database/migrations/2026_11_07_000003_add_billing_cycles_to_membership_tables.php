<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            $table->unsignedTinyInteger('yearly_discount_percent')->default(17)->after('discount_percent');
        });

        Schema::table('membership_subscriptions', function (Blueprint $table) {
            $table->string('billing_cycle', 10)->default('monthly')->after('status');
            $table->unsignedInteger('period_days')->nullable()->after('billing_cycle');
            $table->bigInteger('base_price')->default(0)->after('price_paid');
            $table->bigInteger('discount_amount')->default(0)->after('base_price');

            $table->index(['billing_cycle', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('membership_subscriptions', function (Blueprint $table) {
            $table->dropIndex(['billing_cycle', 'status']);
            $table->dropColumn(['billing_cycle', 'period_days', 'base_price', 'discount_amount']);
        });

        Schema::table('membership_plans', function (Blueprint $table) {
            $table->dropColumn('yearly_discount_percent');
        });
    }
};
