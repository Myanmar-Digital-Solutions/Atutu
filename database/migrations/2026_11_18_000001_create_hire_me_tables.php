<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hire_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('provider_type', 20)->default('individual');
            $table->string('profession', 30);
            $table->string('headline', 120);
            $table->text('bio')->nullable();
            $table->string('business_name', 160)->nullable();
            $table->string('license_number', 80)->nullable();
            $table->text('credentials')->nullable();
            $table->bigInteger('hourly_rate')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->unsignedTinyInteger('experience_years')->default(0);
            $table->unsignedSmallInteger('service_radius_km')->default(10);
            $table->string('base_address', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->boolean('is_online')->default(false);
            $table->boolean('available_now')->default(true);
            $table->string('status', 15)->default('pending');
            $table->string('rejection_reason', 255)->nullable();
            $table->decimal('rating_avg', 3, 2)->default(5);
            $table->unsignedInteger('ratings_count')->default(0);
            $table->unsignedInteger('jobs_completed')->default(0);
            $table->unsignedInteger('cancelled_jobs')->default(0);
            $table->bigInteger('total_earnings')->default(0);
            $table->timestamp('location_updated_at')->nullable();
            $table->timestamp('last_online_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['profession', 'status', 'is_online']);
            $table->index(['status', 'rating_avg']);
            $table->index(['latitude', 'longitude']);
        });

        Schema::create('hire_service_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('professional_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('hire_profile_id')->nullable()->constrained('hire_profiles')->nullOnDelete();
            $table->unsignedBigInteger('accepted_bid_id')->nullable();
            $table->string('profession', 30);
            $table->string('title', 160);
            $table->text('description');
            $table->string('budget_type', 10)->default('fixed');
            $table->bigInteger('budget_min')->nullable();
            $table->bigInteger('budget_max')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->string('urgency', 10)->default('flexible');
            $table->timestamp('scheduled_at')->nullable();
            $table->string('address', 255);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->string('status', 15)->default('open');
            $table->timestamp('bidding_closes_at')->nullable();
            $table->string('payment_status', 15)->default('unpaid');
            $table->bigInteger('agreed_amount')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by', 10)->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'profession', 'created_at']);
            $table->index(['customer_id', 'status']);
            $table->index(['professional_id', 'status']);
        });

        Schema::create('hire_bids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_request_id')->constrained('hire_service_requests')->cascadeOnDelete();
            $table->foreignId('hire_profile_id')->constrained('hire_profiles')->cascadeOnDelete();
            $table->foreignId('professional_id')->constrained('users')->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->string('currency', 3)->default('MMK');
            $table->unsignedSmallInteger('eta_minutes')->nullable();
            $table->text('message')->nullable();
            $table->string('status', 12)->default('pending');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['service_request_id', 'hire_profile_id']);
            $table->index(['hire_profile_id', 'status']);
        });

        Schema::create('hire_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_request_id')->constrained('hire_service_requests')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 30);
            $table->string('message', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('data')->nullable();
            $table->timestamps();

            $table->index(['service_request_id', 'id']);
        });

        Schema::create('hire_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('service_request_id')->unique()->constrained('hire_service_requests')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('professional_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('currency', 3)->default('MMK');
            $table->json('items');
            $table->bigInteger('subtotal');
            $table->bigInteger('platform_fee');
            $table->bigInteger('total');
            $table->bigInteger('professional_payout');
            $table->string('status', 12)->default('issued');
            $table->timestamp('issued_at');
            $table->timestamp('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'created_at']);
            $table->index(['professional_id', 'created_at']);
        });

        Schema::create('hire_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_request_id')->unique()->constrained('hire_service_requests')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('professional_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->index(['professional_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hire_reviews');
        Schema::dropIfExists('hire_invoices');
        Schema::dropIfExists('hire_request_events');
        Schema::dropIfExists('hire_bids');
        Schema::dropIfExists('hire_service_requests');
        Schema::dropIfExists('hire_profiles');
    }
};
