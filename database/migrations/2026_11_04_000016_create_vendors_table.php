<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('description', 500)->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedTinyInteger('commission_rate')->default(10);
            $table->timestamps();

            $table->index('status');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();

            $table->index(['vendor_id', 'is_active']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('commission_amount')->default(0);
            $table->bigInteger('vendor_amount')->default(0);
            $table->string('payout_status', 20)->default('pending');

            $table->index(['vendor_id', 'payout_status']);
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['vendor_id', 'payout_status']);
            $table->dropConstrainedForeignId('vendor_id');
            $table->dropColumn(['commission_amount', 'vendor_amount', 'payout_status']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['vendor_id', 'is_active']);
            $table->dropConstrainedForeignId('vendor_id');
        });

        Schema::dropIfExists('vendors');
    }
};
