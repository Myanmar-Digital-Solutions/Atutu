<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_properties', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 140)->unique();
            $table->string('name', 160);
            $table->string('type', 30)->default('hotel');
            $table->text('description')->nullable();
            $table->string('address', 255);
            $table->string('city', 120);
            $table->string('area', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('amenities')->nullable();
            $table->json('images')->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->string('check_in_time', 5)->default('14:00');
            $table->string('check_out_time', 5)->default('12:00');
            $table->string('cancellation_policy', 30)->default('flexible');
            $table->unsignedSmallInteger('cancellation_free_hours')->default(24);
            $table->unsignedInteger('cancellation_refund_bps')->default(10000);
            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->unsignedInteger('reviews_count')->default(0);
            $table->unsignedBigInteger('min_price')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['city', 'status']);
            $table->index(['status', 'is_featured']);
            $table->index(['provider_user_id', 'status']);
        });

        Schema::create('booking_room_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_property_id')
                ->constrained('booking_properties')
                ->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('max_guests')->default(2);
            $table->unsignedSmallInteger('beds')->default(1);
            $table->unsignedSmallInteger('size_sqm')->nullable();
            $table->unsignedBigInteger('base_price');
            $table->unsignedSmallInteger('total_units')->default(1);
            $table->json('amenities')->nullable();
            $table->json('images')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['booking_property_id', 'is_active']);
        });

        Schema::create('booking_room_inventory', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_room_type_id')
                ->constrained('booking_room_types')
                ->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('total_units');
            $table->unsignedSmallInteger('booked_units')->default(0);
            $table->unsignedBigInteger('price')->nullable();
            $table->boolean('is_closed')->default(false);
            $table->timestamps();

            $table->unique(['booking_room_type_id', 'date'], 'booking_inventory_room_date_unique');
        });

        Schema::create('booking_stays', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_property_id')
                ->constrained('booking_properties')
                ->cascadeOnDelete();
            $table->foreignId('booking_room_type_id')
                ->constrained('booking_room_types')
                ->cascadeOnDelete();
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('confirmed');
            $table->string('payment_status', 20)->default('paid');
            $table->date('check_in');
            $table->date('check_out');
            $table->unsignedSmallInteger('nights');
            $table->unsignedSmallInteger('rooms')->default(1);
            $table->unsignedSmallInteger('guests')->default(1);
            $table->string('guest_name', 120);
            $table->string('guest_phone', 30)->nullable();
            $table->string('guest_email', 190)->nullable();
            $table->text('special_requests')->nullable();
            $table->unsignedBigInteger('nightly_rate');
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('taxes')->default(0);
            $table->unsignedBigInteger('service_fee')->default(0);
            $table->unsignedBigInteger('total');
            $table->string('currency', 3);
            $table->string('cancellation_policy', 30);
            $table->unsignedSmallInteger('cancellation_free_hours')->default(24);
            $table->unsignedInteger('cancellation_refund_bps')->default(10000);
            $table->unsignedBigInteger('refund_amount')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['booking_property_id', 'check_in']);
            $table->index(['status', 'check_out']);
            $table->index(['provider_user_id', 'status']);
        });

        Schema::create('booking_stay_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_stay_id')
                ->unique()
                ->constrained('booking_stays')
                ->cascadeOnDelete();
            $table->foreignId('booking_property_id')
                ->constrained('booking_properties')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->unsignedTinyInteger('cleanliness')->nullable();
            $table->unsignedTinyInteger('location')->nullable();
            $table->unsignedTinyInteger('service')->nullable();
            $table->unsignedTinyInteger('value')->nullable();
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->index(['booking_property_id', 'rating']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('booking_events', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->string('category', 40)->default('other');
            $table->string('cover_image_url', 500)->nullable();
            $table->json('images')->nullable();
            $table->string('venue_name', 160);
            $table->string('address', 255)->nullable();
            $table->string('city', 120);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('timezone', 64)->default('Asia/Yangon');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('doors_open_at')->nullable();
            $table->string('organizer_name', 160);
            $table->foreignId('organizer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->dateTime('sales_start_at')->nullable();
            $table->dateTime('sales_end_at')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->boolean('is_featured')->default(false);
            $table->unsignedSmallInteger('age_limit')->default(0);
            $table->text('terms')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['city', 'starts_at']);
            $table->index(['status', 'starts_at']);
            $table->index(['organizer_user_id', 'status']);
        });

        Schema::create('booking_ticket_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_event_id')
                ->constrained('booking_events')
                ->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price');
            $table->unsignedInteger('quantity_total');
            $table->unsignedInteger('quantity_sold')->default(0);
            $table->unsignedSmallInteger('min_per_order')->default(1);
            $table->unsignedSmallInteger('max_per_order')->default(10);
            $table->string('section', 80)->nullable();
            $table->dateTime('sales_start_at')->nullable();
            $table->dateTime('sales_end_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['booking_event_id', 'is_active']);
        });

        Schema::create('booking_ticket_orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_event_id')
                ->constrained('booking_events')
                ->cascadeOnDelete();
            $table->string('status', 20)->default('paid');
            $table->string('payment_status', 20)->default('paid');
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('service_fee')->default(0);
            $table->unsignedBigInteger('total');
            $table->string('currency', 3);
            $table->unsignedBigInteger('refund_amount')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['booking_event_id', 'status']);
        });

        Schema::create('booking_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_ticket_order_id')
                ->constrained('booking_ticket_orders')
                ->cascadeOnDelete();
            $table->foreignId('booking_ticket_type_id')
                ->constrained('booking_ticket_types')
                ->cascadeOnDelete();
            $table->foreignId('booking_event_id')
                ->constrained('booking_events')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40)->unique();
            $table->string('attendee_name', 120);
            $table->string('attendee_email', 190)->nullable();
            $table->string('seat', 40)->nullable();
            $table->string('status', 20)->default('valid');
            $table->timestamp('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();

            $table->index(['booking_event_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['booking_ticket_type_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_tickets');
        Schema::dropIfExists('booking_ticket_orders');
        Schema::dropIfExists('booking_ticket_types');
        Schema::dropIfExists('booking_events');
        Schema::dropIfExists('booking_stay_reviews');
        Schema::dropIfExists('booking_stays');
        Schema::dropIfExists('booking_room_inventory');
        Schema::dropIfExists('booking_room_types');
        Schema::dropIfExists('booking_properties');
    }
};
