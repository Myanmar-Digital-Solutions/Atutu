<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Returns are requested against the customer order; vendor sub-orders
        // are optional because platform-owned items have no vendor order.
        Schema::table('shop_return_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('vendor_order_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('shop_return_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('vendor_order_id')->nullable(false)->change();
        });
    }
};
