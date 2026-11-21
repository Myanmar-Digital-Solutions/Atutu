<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cinema_venues', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 140)->unique();
            $table->string('name', 160);
            $table->string('address', 255);
            $table->string('city', 120);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('images')->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->unsignedSmallInteger('screen_count')->default(1);
            $table->string('currency', 3)->default('MMK');
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['city', 'status']);
            $table->index(['provider_user_id', 'status']);
        });

        Schema::create('cinema_movies', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('title', 160);
            $table->text('synopsis')->nullable();
            $table->json('genres')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(90);
            $table->string('age_rating', 10)->default('G');
            $table->string('language', 60)->nullable();
            $table->date('release_date')->nullable();
            $table->string('poster_url', 500)->nullable();
            $table->string('backdrop_url', 500)->nullable();
            $table->string('trailer_url', 500)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'release_date']);
            $table->index(['status', 'is_featured']);
        });

        Schema::create('cinema_showtimes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cinema_venue_id')
                ->constrained('cinema_venues')
                ->cascadeOnDelete();
            $table->foreignId('cinema_movie_id')
                ->constrained('cinema_movies')
                ->cascadeOnDelete();
            $table->string('screen_name', 80);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->unsignedBigInteger('base_price');
            $table->string('currency', 3)->default('MMK');
            $table->unsignedInteger('total_seats');
            $table->unsignedInteger('seats_sold')->default(0);
            $table->string('status', 20)->default('scheduled');
            $table->dateTime('sales_start_at')->nullable();
            $table->dateTime('sales_end_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['cinema_movie_id', 'starts_at']);
            $table->index(['cinema_venue_id', 'starts_at']);
            $table->index(['status', 'starts_at']);
        });

        Schema::create('cinema_orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cinema_showtime_id')
                ->constrained('cinema_showtimes')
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
            $table->index(['cinema_showtime_id', 'status']);
        });

        Schema::create('cinema_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cinema_order_id')
                ->constrained('cinema_orders')
                ->cascadeOnDelete();
            $table->foreignId('cinema_showtime_id')
                ->constrained('cinema_showtimes')
                ->cascadeOnDelete();
            $table->foreignId('cinema_movie_id')
                ->constrained('cinema_movies')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40)->unique();
            $table->string('seat', 40)->nullable();
            $table->string('attendee_name', 120);
            $table->string('attendee_email', 190)->nullable();
            $table->string('status', 20)->default('valid');
            $table->timestamp('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();

            $table->index(['cinema_showtime_id', 'status']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cinema_tickets');
        Schema::dropIfExists('cinema_orders');
        Schema::dropIfExists('cinema_showtimes');
        Schema::dropIfExists('cinema_movies');
        Schema::dropIfExists('cinema_venues');
    }
};
