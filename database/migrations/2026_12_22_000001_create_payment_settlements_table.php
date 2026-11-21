<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('module', 40)->index();
            $table->string('event', 80)->index();
            $table->string('status', 20)->default('settled')->index();
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('commission_amount')->default(0);
            $table->string('currency', 3)->default('ATT');
            $table->string('reference', 96)->nullable()->index();
            $table->string('handler', 120)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['module', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_settlements');
    }
};
