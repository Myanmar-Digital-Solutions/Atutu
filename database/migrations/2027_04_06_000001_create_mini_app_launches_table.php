<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mini_app_launches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // The slug, not a foreign key into mini_apps: the launcher registry is
            // admin-editable and rows are deleted and re-synced by manifests, and a
            // member's history must never block or be silently erased by that.
            $table->string('slug', 64);
            $table->dateTime('launched_at');
            $table->timestamps();

            $table->unique(['user_id', 'slug'], 'mini_app_launches_unique');
            $table->index(['user_id', 'launched_at'], 'mini_app_launches_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mini_app_launches');
    }
};
