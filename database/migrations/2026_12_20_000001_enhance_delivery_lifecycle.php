<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->foreignId('driver_user_id')
                ->nullable()
                ->after('courier_partner_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('driver_name', 120)->nullable();
            $table->string('driver_phone', 32)->nullable();

            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('in_transit_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('delayed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason', 255)->nullable();

            $table->string('recipient_name', 120)->nullable();
            $table->text('pod_notes')->nullable();
            $table->decimal('pod_lat', 10, 7)->nullable();
            $table->decimal('pod_lng', 10, 7)->nullable();

            $table->unsignedTinyInteger('rating')->nullable();
            $table->string('rating_note', 500)->nullable();
            $table->timestamp('rated_at')->nullable();

            $table->decimal('current_lat', 10, 7)->nullable();
            $table->decimal('current_lng', 10, 7)->nullable();
            $table->timestamp('location_updated_at')->nullable();

            $table->index(['courier_partner_id', 'status']);
            $table->index(['driver_user_id', 'status']);
        });

        Schema::table('delivery_events', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('delivery_id')->constrained()->nullOnDelete();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
        });

        Schema::create('delivery_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12)->default('photo');
            $table->string('path', 255);
            $table->string('mime', 80);
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamps();

            $table->index('delivery_id');
        });

        Schema::create('delivery_track_points', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy', 6, 1)->nullable();
            $table->decimal('heading', 5, 1)->nullable();
            $table->decimal('speed_kph', 5, 1)->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['delivery_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_track_points');
        Schema::dropIfExists('delivery_proofs');

        Schema::table('delivery_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['latitude', 'longitude']);
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropIndex(['courier_partner_id', 'status']);
            $table->dropIndex(['driver_user_id', 'status']);
            $table->dropConstrainedForeignId('driver_user_id');
            $table->dropColumn([
                'driver_name',
                'driver_phone',
                'accepted_at',
                'picked_up_at',
                'in_transit_at',
                'arrived_at',
                'delayed_at',
                'failed_at',
                'failure_reason',
                'recipient_name',
                'pod_notes',
                'pod_lat',
                'pod_lng',
                'rating',
                'rating_note',
                'rated_at',
                'current_lat',
                'current_lng',
                'location_updated_at',
            ]);
        });
    }
};
