<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outbox_events')) {
            return;
        }

        Schema::create('outbox_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 120);
            $table->json('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            // DATETIME (not TIMESTAMP) so MariaDB strict mode does not assign an
            // implicit zero-date default to a second nullable timing column.
            $table->dateTime('available_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'available_at'], 'outbox_events_status_available_index');
            $table->index('event', 'outbox_events_event_index');
        });
    }

    public function down(): void
    {
        // Additive-only: the outbox is never dropped on rollback.
    }
};
