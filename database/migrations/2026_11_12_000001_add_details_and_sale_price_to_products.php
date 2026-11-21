<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->bigInteger('sale_price')->nullable()->after('price');
            $table->timestamp('sale_ends_at')->nullable()->after('sale_price');
            $table->string('brand', 120)->nullable()->after('description');
            $table->string('condition', 20)->default('new')->after('brand');
            $table->unsignedInteger('weight_grams')->nullable()->after('stock_quantity');
            $table->unsignedInteger('width_cm')->nullable()->after('weight_grams');
            $table->unsignedInteger('height_cm')->nullable()->after('width_cm');
            $table->unsignedInteger('length_cm')->nullable()->after('height_cm');
            $table->json('tags')->nullable()->after('length_cm');
            $table->string('warranty_info', 255)->nullable()->after('tags');
            $table->string('return_policy', 500)->nullable()->after('warranty_info');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'sale_price',
                'sale_ends_at',
                'brand',
                'condition',
                'weight_grams',
                'width_cm',
                'height_cm',
                'length_cm',
                'tags',
                'warranty_info',
                'return_policy',
            ]);
        });
    }
};
