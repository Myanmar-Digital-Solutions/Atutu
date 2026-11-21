<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('tagline', 140)->nullable();
            $table->string('phone', 32);
            $table->string('color', 9)->default('#0f766e');
            $table->unsignedInteger('base_fee')->default(2500);
            $table->unsignedInteger('per_kg')->default(600);
            $table->unsignedInteger('per_km')->default(220);
            $table->string('status', 20)->default('pending');
            $table->string('review_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->foreignId('courier_partner_id')
                ->nullable()
                ->after('user_id')
                ->constrained()
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('courier_partner_id');
        });

        Schema::dropIfExists('courier_partners');
    }
};
