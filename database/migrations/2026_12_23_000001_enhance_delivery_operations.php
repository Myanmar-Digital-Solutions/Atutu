<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('courier_partner_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedSmallInteger('capacity')->default(10);
            $table->unsignedSmallInteger('booked')->default(0);
            $table->timestamps();

            $table->unique(['courier_partner_id', 'starts_at']);
            $table->index('starts_at');
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('receipt_status', 20)->default('pending')->after('rating_note');
            $table->string('receipt_condition', 20)->nullable();
            $table->string('received_by', 120)->nullable();
            $table->text('receipt_note')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('cod_amount')->nullable();
            $table->timestamp('cod_collected_at')->nullable();
            $table->foreignId('warehouse_slot_id')->nullable()->constrained('warehouse_slots')->nullOnDelete();

            $table->index('receipt_status');
        });

        Schema::create('delivery_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name', 120)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('address', 255);
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('departed_at')->nullable();
            $table->timestamps();

            $table->unique(['delivery_id', 'position']);
            $table->index(['delivery_id', 'status']);
        });

        Schema::table('delivery_events', function (Blueprint $table) {
            $table->string('client_id', 64)->nullable()->unique();
        });

        Schema::table('delivery_track_points', function (Blueprint $table) {
            $table->string('client_id', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_track_points', function (Blueprint $table) {
            $table->dropUnique(['client_id']);
            $table->dropColumn('client_id');
        });

        Schema::table('delivery_events', function (Blueprint $table) {
            $table->dropUnique(['client_id']);
            $table->dropColumn('client_id');
        });

        Schema::dropIfExists('warehouse_slots');
        Schema::dropIfExists('delivery_stops');

        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropIndex(['receipt_status']);
            $table->dropConstrainedForeignId('warehouse_slot_id');
            $table->dropColumn([
                'receipt_status',
                'receipt_condition',
                'received_by',
                'receipt_note',
                'received_at',
                'cod_amount',
                'cod_collected_at',
            ]);
        });
    }
};
