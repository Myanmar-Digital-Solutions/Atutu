<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hazard_bulletins', function (Blueprint $table) {
            $table->id();
            $table->string('hazard', 32);
            $table->string('severity', 12)->default('warning');
            $table->string('title', 180);
            $table->string('title_myanmar', 180)->nullable();
            $table->text('body');
            $table->text('body_myanmar')->nullable();
            $table->json('advice')->nullable();
            $table->string('place', 160)->nullable();
            $table->decimal('lat', 9, 6)->nullable();
            $table->decimal('lng', 9, 6)->nullable();
            $table->unsignedInteger('radius_km')->default(0);
            $table->string('source_name', 140);
            $table->string('source_url', 400)->nullable();
            $table->timestamp('published_at');
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'published_at']);
            $table->index(['hazard', 'is_active']);
            $table->index(['lat', 'lng']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hazard_bulletins');
    }
};
