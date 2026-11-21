<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_layout_requests', function (Blueprint $table) {
            $table->id();
            $table->string('target', 40);
            $table->unsignedBigInteger('subject_id')->default(0);
            $table->string('status', 16)->default('pending');
            $table->string('source', 12)->default('auto');
            $table->json('layout')->nullable();
            $table->string('error')->nullable();
            $table->string('driver', 16)->nullable();
            $table->string('model', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['target', 'subject_id']);
            $table->index(['status', 'target']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_layout_requests');
    }
};
