<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_venues', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 140)->unique();
            $table->string('name', 160);
            $table->string('cuisine', 80);
            $table->text('description')->nullable();
            $table->string('address', 255);
            $table->string('city', 120);
            $table->string('area', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('phone', 30)->nullable();
            $table->unsignedTinyInteger('price_level')->default(2);
            $table->json('opening_hours')->nullable();
            $table->json('amenities')->nullable();
            $table->json('images')->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->unsignedInteger('reviews_count')->default(0);
            $table->unsignedBigInteger('deposit_amount')->default(0);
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

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dining_venue_id')
                ->constrained('dining_venues')
                ->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedSmallInteger('capacity')->default(2);
            $table->string('area', 80)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['dining_venue_id', 'is_active']);
        });

        Schema::create('dining_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_venue_id')
                ->constrained('dining_venues')
                ->cascadeOnDelete();
            $table->foreignId('dining_table_id')->nullable()->constrained('dining_tables')->nullOnDelete();
            $table->foreignId('provider_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('confirmed');
            $table->string('payment_status', 20)->default('paid');
            $table->date('reservation_date');
            $table->string('reservation_time', 5);
            $table->unsignedSmallInteger('party_size');
            $table->string('guest_name', 120);
            $table->string('guest_phone', 30)->nullable();
            $table->string('guest_email', 190)->nullable();
            $table->text('special_requests')->nullable();
            $table->unsignedBigInteger('deposit_amount')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->string('currency', 3);
            $table->unsignedBigInteger('refund_amount')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('seated_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['dining_venue_id', 'reservation_date']);
            $table->index(['provider_user_id', 'status']);
            $table->index(['dining_table_id', 'reservation_date', 'reservation_time'], 'dining_table_slot_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_reservations');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('dining_venues');
    }
};
