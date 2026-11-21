<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_listing_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_listing_id')->constrained()->cascadeOnDelete();
            $table->string('path', 500);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['trade_listing_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_listing_images');
    }
};
