<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ride_id')->nullable()
                ->constrained('taxi_rides')->nullOnDelete();
            $table->string('transport', 12)->default('other');
            $table->string('title', 120);
            $table->string('destination_label', 160);
            $table->decimal('destination_lat', 10, 7);
            $table->decimal('destination_lng', 10, 7);
            $table->unsignedSmallInteger('radius_m')->default(500);
            $table->unsignedSmallInteger('lead_m')->default(1500);
            $table->string('status', 16)->default('active');
            $table->timestamp('approach_notified_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('last_distance_m')->nullable();
            $table->timestamp('last_observed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['ride_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_alerts');
    }
};
