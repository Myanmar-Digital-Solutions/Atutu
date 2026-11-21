<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->string('kind', 16)->default('transfer');
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->string('note', 100)->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['sender_id', 'id']);
            $table->index(['recipient_id', 'status']);
        });

        Schema::create('wallet_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('amount');
            $table->string('status', 16)->default('succeeded');
            $table->string('gateway_reference', 64)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
        });

        Schema::create('red_packets', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('type', 16)->default('lucky');
            $table->bigInteger('total_amount');
            $table->unsignedInteger('total_count');
            $table->bigInteger('remaining_amount');
            $table->unsignedInteger('remaining_count');
            $table->string('greeting', 50);
            $table->string('status', 16)->default('active');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['conversation_id', 'status']);
            $table->index(['sender_id', 'id']);
        });

        Schema::create('red_packet_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('red_packet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->timestamps();

            $table->unique(['red_packet_id', 'user_id']);
            $table->index(['user_id', 'id']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->nullableMorphs('reference');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropMorphs('reference');
        });

        Schema::dropIfExists('red_packet_claims');
        Schema::dropIfExists('red_packets');
        Schema::dropIfExists('wallet_withdrawals');
        Schema::dropIfExists('wallet_transfers');
    }
};
