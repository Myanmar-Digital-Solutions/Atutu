<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('payment_method_id')->constrained()->nullOnDelete();
            $table->string('coupon_code', 40)->nullable()->after('coupon_id');
            $table->bigInteger('discount_total')->default(0)->after('shipping_fee');
            $table->bigInteger('membership_discount')->default(0)->after('discount_total');
            $table->bigInteger('coupon_discount')->default(0)->after('membership_discount');
            $table->unsignedInteger('points_redeemed')->default(0)->after('coupon_discount');
            $table->bigInteger('points_discount')->default(0)->after('points_redeemed');
            $table->unsignedInteger('points_earned')->default(0)->after('points_discount');
            $table->timestamp('points_awarded_at')->nullable()->after('paid_at');
            $table->json('discount_details')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn([
                'coupon_code',
                'discount_total',
                'membership_discount',
                'coupon_discount',
                'points_redeemed',
                'points_discount',
                'points_earned',
                'points_awarded_at',
                'discount_details',
            ]);
        });
    }
};
