<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cinema_venues', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->string('phone', 30)->nullable();
            $table->json('amenities')->nullable();
        });

        Schema::table('cinema_showtimes', function (Blueprint $table) {
            $table->json('seat_layout')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reminder_sent_at')->nullable();

            $table->index('reminder_sent_at');
        });

        Schema::create('cinema_showtime_seats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cinema_showtime_id')
                ->constrained('cinema_showtimes')
                ->cascadeOnDelete();
            $table->string('seat_code', 20);
            $table->string('row_label', 10);
            $table->unsignedSmallInteger('seat_number');
            $table->string('status', 20)->default('available');
            $table->unsignedBigInteger('cinema_ticket_id')->nullable();
            $table->timestamps();

            $table->unique(['cinema_showtime_id', 'seat_code']);
            $table->index(['cinema_showtime_id', 'status']);
            $table->index('cinema_ticket_id');
        });

        Schema::table('cinema_tickets', function (Blueprint $table) {
            $table->foreignId('cinema_seat_id')->nullable()->constrained('cinema_showtime_seats')->nullOnDelete();
            $table->string('seat_row', 10)->nullable();
            $table->unsignedSmallInteger('seat_number')->nullable();

            $table->unique(['cinema_showtime_id', 'cinema_seat_id']);
            $table->index(['cinema_showtime_id', 'seat']);
        });

        Schema::create('cinema_watchlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cinema_movie_id')
                ->constrained('cinema_movies')
                ->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'cinema_movie_id']);
        });

        Schema::create('cinema_waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cinema_showtime_id')
                ->constrained('cinema_showtimes')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->string('status', 20)->default('waiting');
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();

            $table->unique(['cinema_showtime_id', 'user_id']);
            $table->index(['cinema_showtime_id', 'status']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cinema_waitlist_entries');
        Schema::dropIfExists('cinema_watchlist_entries');

        Schema::table('cinema_tickets', function (Blueprint $table) {
            $table->dropUnique(['cinema_showtime_id', 'cinema_seat_id']);
            $table->dropIndex(['cinema_showtime_id', 'seat']);
            $table->dropConstrainedForeignId('cinema_seat_id');
            $table->dropColumn(['seat_row', 'seat_number']);
        });

        Schema::dropIfExists('cinema_showtime_seats');

        Schema::table('cinema_showtimes', function (Blueprint $table) {
            $table->dropIndex(['reminder_sent_at']);
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['seat_layout', 'cancelled_at', 'cancel_reason', 'reminder_sent_at']);
        });

        Schema::table('cinema_venues', function (Blueprint $table) {
            $table->dropColumn(['description', 'phone', 'amenities']);
        });
    }
};
