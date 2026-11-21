<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dictionary_entries', function (Blueprint $table) {
            $table->id();
            $table->string('word', 120);
            $table->string('myanmar', 255);
            $table->string('pronunciation', 160)->nullable();
            $table->string('part_of_speech', 40)->nullable();
            $table->text('definition');
            $table->text('example')->nullable();
            $table->text('example_myanmar')->nullable();
            $table->string('category', 40)->default('everyday');
            $table->json('synonyms')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->timestamps();

            $table->index('word');
            $table->index('category');
        });

        Schema::create('dictionary_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dictionary_entry_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'dictionary_entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dictionary_favorites');
        Schema::dropIfExists('dictionary_entries');
    }
};
