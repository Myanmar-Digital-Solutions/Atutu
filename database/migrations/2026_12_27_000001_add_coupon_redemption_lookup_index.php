<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupon_redemptions', function (Blueprint $table) {
            // Per-user redemption counts are checked on every coupon list and
            // quote; the composite index keeps those lookups cheap.
            $table->index(['coupon_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('coupon_redemptions', function (Blueprint $table) {
            $table->dropIndex(['coupon_id', 'user_id']);
        });
    }
};
