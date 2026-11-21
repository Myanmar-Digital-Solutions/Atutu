<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_service_offices', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 160);
            $table->string('name_myanmar', 255)->nullable();
            $table->string('address', 255);
            $table->string('township', 80)->nullable();
            $table->string('city', 60);
            $table->string('phone', 60)->nullable();
            $table->string('opening_hours', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();

            $table->index('city');
        });

        Schema::create('public_services', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 100)->unique();
            $table->string('name', 160);
            $table->string('name_myanmar', 255)->nullable();
            $table->string('category', 40);
            $table->text('summary');
            $table->text('description')->nullable();
            $table->unsignedInteger('fee')->nullable();
            $table->string('fee_note', 120)->nullable();
            $table->string('processing_time', 120)->nullable();
            $table->json('required_documents')->nullable();
            $table->json('steps')->nullable();
            $table->foreignId('office_id')->nullable()
                ->constrained('public_service_offices')->nullOnDelete();
            $table->string('phone', 60)->nullable();
            $table->string('website', 255)->nullable();
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('category');
            $table->index(['is_active', 'is_featured']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_services');
        Schema::dropIfExists('public_service_offices');
    }
};
