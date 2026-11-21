<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bus_routes', function (Blueprint $table) {
            $table->id();
            $table->string('line_number', 10);
            $table->string('origin', 180);
            $table->string('destination', 180);
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
            $table->index('line_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bus_routes');
    }
};
