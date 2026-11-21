<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shop_return_items')) {
            Schema::create('shop_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shop_return_request_id')->constrained()->cascadeOnDelete();
                $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('quantity');
                $table->bigInteger('refund_amount')->default(0);
                $table->timestamps();

                $table->unique(['shop_return_request_id', 'order_item_id']);
                $table->index(['order_item_id', 'id']);
            });
        }

        if (! Schema::hasColumn('inventory_transactions', 'shop_return_request_id')) {
            Schema::table('inventory_transactions', function (Blueprint $table) {
                $table->foreignId('shop_return_request_id')->nullable()->after('order_id')
                    ->constrained('shop_return_requests')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inventory_transactions', 'shop_return_request_id')) {
            Schema::table('inventory_transactions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('shop_return_request_id');
            });
        }

        Schema::dropIfExists('shop_return_items');
    }
};
