<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publishers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 160);
            $table->string('slug', 180)->unique();
            $table->text('description')->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->string('website', 255)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('publisher_id')->nullable()->after('vendor_id')
                ->constrained()->nullOnDelete();
        });

        Schema::create('product_royalty_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('role', 32);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('publisher_id')->nullable()->constrained()->nullOnDelete();
            $table->string('display_name', 160)->nullable();
            $table->unsignedSmallInteger('share_bps')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['product_id', 'position']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('royalty_total')->default(0)->after('vendor_amount');
        });

        Schema::create('order_item_royalty_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('publisher_id')->nullable()->constrained()->nullOnDelete();
            $table->string('role', 32);
            $table->string('label', 160)->nullable();
            $table->unsignedSmallInteger('share_bps')->default(0);
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('status', 16)->default('pending');
            $table->foreignId('wallet_transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index(['order_item_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_item_royalty_splits');
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('royalty_total');
        });
        Schema::dropIfExists('product_royalty_splits');
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('publisher_id');
        });
        Schema::dropIfExists('publishers');
    }
};
