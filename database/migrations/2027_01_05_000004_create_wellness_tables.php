<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wellness_venues', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 140)->unique();
            $table->string('name', 160);
            $table->string('type', 40)->default('spa');
            $table->text('description')->nullable();
            $table->string('address', 255);
            $table->string('city', 120);
            $table->string('area', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('images')->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->string('open_time', 5)->default('08:00');
            $table->string('close_time', 5)->default('20:00');
            $table->string('currency', 3)->default('MMK');
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['city', 'status']);
            $table->index(['type', 'status']);
            $table->index(['provider_user_id', 'status']);
        });

        Schema::create('wellness_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wellness_venue_id')
                ->constrained('wellness_venues')
                ->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('type', 40)->default('treatment');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(60);
            $table->unsignedBigInteger('price');
            $table->unsignedSmallInteger('capacity')->default(1);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['wellness_venue_id', 'is_active']);
        });

        Schema::create('wellness_appointments', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wellness_venue_id')
                ->constrained('wellness_venues')
                ->cascadeOnDelete();
            $table->foreignId('wellness_service_id')
                ->constrained('wellness_services')
                ->cascadeOnDelete();
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('confirmed');
            $table->string('payment_status', 20)->default('paid');
            $table->date('appointment_date');
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->string('guest_name', 120);
            $table->string('guest_phone', 30)->nullable();
            $table->string('guest_email', 190)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('service_fee')->default(0);
            $table->unsignedBigInteger('total');
            $table->string('currency', 3);
            $table->unsignedBigInteger('refund_amount')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['wellness_venue_id', 'appointment_date']);
            $table->index(['wellness_service_id', 'appointment_date', 'start_time'], 'wellness_service_slot_index');
            $table->index(['provider_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wellness_appointments');
        Schema::dropIfExists('wellness_services');
        Schema::dropIfExists('wellness_venues');
    }
};
