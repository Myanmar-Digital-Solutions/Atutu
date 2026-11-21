<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('install_id', 64)->unique();
            $table->string('platform', 16)->default('android');
            $table->string('device_name', 120)->nullable();
            $table->string('device_model', 120)->nullable();
            $table->string('manufacturer', 120)->nullable();
            $table->string('os_version', 60)->nullable();
            $table->string('app_version', 40)->nullable();
            $table->string('app_build', 40)->nullable();
            $table->string('locale', 20)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->boolean('is_tablet')->default(false);
            $table->string('push_token', 512)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('uninstall_secret', 64);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('uninstalled_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'last_seen_at']);
            $table->index('last_seen_at');
            $table->index('platform');
        });

        Schema::create('device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->json('properties')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['device_id', 'occurred_at']);
            $table->index(['user_id', 'occurred_at']);
            $table->index(['name', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_events');
        Schema::dropIfExists('devices');
    }
};
