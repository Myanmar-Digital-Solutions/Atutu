<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_recordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('call_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recorder_id')->constrained('users')->cascadeOnDelete();
            // recording -> pending (stopped, waiting for the device to upload)
            // -> ready. pending can fall to unavailable, ready can fall to expired.
            $table->string('status', 16)->default('recording')->index();
            $table->string('media', 8)->default('audio');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            // Set only once the file has landed. A pending row is deliberately
            // address-less: it records that a capture was announced, not that
            // anything was kept.
            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->string('mime', 64)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('stop_reason', 24)->nullable();
            $table->unsignedBigInteger('stopped_by')->nullable();
            $table->timestamps();

            $table->index(['call_id', 'status']);
            $table->index(['conversation_id', 'created_at']);
            $table->index(['status', 'expires_at']);
            $table->index(['status', 'stopped_at']);
            $table->foreign('stopped_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_recordings');
    }
};
