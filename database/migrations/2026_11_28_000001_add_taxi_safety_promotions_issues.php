<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxi_safety_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('phone', 40);
            $table->string('relationship', 40)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('notify_on_ride')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_primary']);
        });

        Schema::create('taxi_safety_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('ride_id')->nullable()->constrained('taxi_rides')->nullOnDelete();
            $table->string('type', 24)->default('sos');
            $table->string('status', 16)->default('open');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->text('message')->nullable();
            $table->json('metadata')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'type']);
            $table->index(['ride_id', 'type']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('taxi_promotions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->string('type', 12)->default('percent');
            $table->unsignedBigInteger('value')->default(0);
            $table->bigInteger('max_discount')->nullable();
            $table->bigInteger('min_fare')->default(0);
            $table->foreignId('vehicle_type_id')->nullable()->constrained('taxi_vehicle_types')->nullOnDelete();
            $table->boolean('first_ride_only')->default(false);
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedSmallInteger('per_user_limit')->default(1);
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'starts_at', 'ends_at']);
        });

        Schema::create('taxi_promotion_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promotion_id')->constrained('taxi_promotions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('ride_id')->nullable()->constrained('taxi_rides')->nullOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('taxi_quotes')->nullOnDelete();
            $table->string('code', 40);
            $table->bigInteger('discount_amount')->default(0);
            $table->string('status', 12)->default('applied');
            $table->timestamps();

            $table->index(['promotion_id', 'user_id']);
            $table->index(['user_id', 'status']);
            $table->index('ride_id');
        });

        Schema::create('taxi_ride_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->constrained('taxi_rides')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('subject', 120);
            $table->text('description');
            $table->string('status', 16)->default('open');
            $table->text('resolution')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'type']);
            $table->index(['ride_id', 'status']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('taxi_quotes', function (Blueprint $table) {
            $table->foreignId('promotion_id')->nullable()->constrained('taxi_promotions')->nullOnDelete();
            $table->string('promotion_code', 40)->nullable();
            $table->bigInteger('discount_amount')->default(0);
            $table->json('preferences')->nullable();
            $table->string('pickup_note', 160)->nullable();
        });

        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->foreignId('promotion_id')->nullable()->constrained('taxi_promotions')->nullOnDelete();
            $table->string('promotion_code', 40)->nullable();
            $table->bigInteger('discount_amount')->default(0);
            $table->json('preferences')->nullable();
            $table->string('pickup_note', 160)->nullable();
            $table->string('pickup_pin', 4)->nullable();
            $table->timestamp('pickup_verified_at')->nullable();
            $table->string('share_token', 48)->nullable()->unique();
            $table->timestamp('share_expires_at')->nullable();

            $table->index('promotion_code');
        });
    }

    public function down(): void
    {
        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->dropUnique(['share_token']);
            $table->dropIndex(['promotion_code']);
            $table->dropForeign(['promotion_id']);
            $table->dropColumn([
                'promotion_id',
                'promotion_code',
                'discount_amount',
                'preferences',
                'pickup_note',
                'pickup_pin',
                'pickup_verified_at',
                'share_token',
                'share_expires_at',
            ]);
        });

        Schema::table('taxi_quotes', function (Blueprint $table) {
            $table->dropForeign(['promotion_id']);
            $table->dropColumn([
                'promotion_id',
                'promotion_code',
                'discount_amount',
                'preferences',
                'pickup_note',
            ]);
        });

        Schema::dropIfExists('taxi_ride_issues');
        Schema::dropIfExists('taxi_promotion_redemptions');
        Schema::dropIfExists('taxi_promotions');
        Schema::dropIfExists('taxi_safety_events');
        Schema::dropIfExists('taxi_safety_contacts');
    }
};
