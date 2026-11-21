<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('product_type', 20)->default('physical')->after('slug');
            $table->string('digital_path', 500)->nullable()->after('image_url');
            $table->string('digital_file_name', 255)->nullable()->after('digital_path');
            $table->string('digital_mime', 120)->nullable()->after('digital_file_name');
            $table->unsignedBigInteger('digital_size')->nullable()->after('digital_mime');
            $table->unsignedInteger('duration_seconds')->nullable()->after('digital_size');

            $table->index(['product_type', 'is_active']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('product_type', 20)->default('physical')->after('product_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('product_type');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['product_type', 'is_active']);
            $table->dropColumn([
                'product_type',
                'digital_path',
                'digital_file_name',
                'digital_mime',
                'digital_size',
                'duration_seconds',
            ]);
        });
    }
};
