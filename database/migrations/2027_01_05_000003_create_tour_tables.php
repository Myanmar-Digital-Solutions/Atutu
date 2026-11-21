<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tours', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('title', 160);
            $table->string('summary', 500)->nullable();
            $table->text('description')->nullable();
            $table->string('category', 40)->default('day_trip');
            $table->string('city', 120);
            $table->string('meeting_point', 255)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(240);
            $table->json('includes')->nullable();
            $table->json('excludes')->nullable();
            $table->json('images')->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->unsignedBigInteger('base_price');
            $table->string('currency', 3)->default('MMK');
            $table->unsignedSmallInteger('min_participants')->default(1);
            $table->unsignedSmallInteger('max_participants')->default(20);
            $table->string('operator_name', 160);
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['city', 'status']);
            $table->index(['category', 'status']);
            $table->index(['provider_user_id', 'status']);
        });

        Schema::create('tour_departures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tour_id')->constrained('tours')->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->unsignedSmallInteger('capacity')->default(20);
            $table->unsignedSmallInteger('participants')->default(0);
            $table->unsignedBigInteger('price')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->dateTime('sales_start_at')->nullable();
            $table->dateTime('sales_end_at')->nullable();
            $table->timestamps();

            $table->index(['tour_id', 'starts_at']);
            $table->index(['status', 'starts_at']);
        });

        Schema::create('tour_bookings', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tour_id')->constrained('tours')->cascadeOnDelete();
            $table->foreignId('tour_departure_id')->constrained('tour_departures')->cascadeOnDelete();
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('confirmed');
            $table->string('payment_status', 20)->default('paid');
            $table->unsignedSmallInteger('participants');
            $table->string('contact_name', 120);
            $table->string('contact_phone', 30)->nullable();
            $table->string('contact_email', 190)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('service_fee')->default(0);
            $table->unsignedBigInteger('total');
            $table->string('currency', 3);
            $table->unsignedBigInteger('refund_amount')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['tour_id', 'status']);
            $table->index(['provider_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tour_bookings');
        Schema::dropIfExists('tour_departures');
        Schema::dropIfExists('tours');
    }
};
