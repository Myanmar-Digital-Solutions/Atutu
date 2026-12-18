<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A trade-expo vertical: the fair, its halls, the booths inside them, who is
 * standing in each booth, what is on the programme, what the organisers are saying
 * right now, and where the visitors actually went.
 *
 * These tables are the platform half, not the suite half: a walk-in visitor reads
 * them with no account at all, so they sit on the default connection beside the
 * event catalogue they borrow ticketing from rather than behind `workspace_id`.
 *
 * Booth geometry is stored as a rectangle in the hall's own pixel space rather than
 * latitude/longitude, because an expo floor plan has no usable geographic meaning
 * and a rendered plan is what a visitor is actually looking at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expo_events', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('name', 160);
            $table->string('name_myanmar', 191)->nullable();
            $table->string('tagline', 200)->nullable();
            $table->text('description')->nullable();

            $table->string('organizer_name', 160)->nullable();
            $table->foreignId('organizer_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('venue_name', 160);
            $table->string('venue_address', 255)->nullable();
            $table->string('city', 120)->default('Naypyidaw');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('daily_open_time', 5)->default('09:00');
            $table->string('daily_close_time', 5)->default('18:00');

            // The application runs on UTC, so a fair's own clock has to be carried with
            // it: "doors 09:00" is a wall-clock time at the venue, and without this the
            // open chip flips six and a half hours away from what the gatekeeper sees.
            $table->string('timezone', 64)->default('Asia/Yangon');
            $table->unsignedInteger('expected_visitors')->nullable();

            // Ticketing is not re-invented here: an expo that sells entry borrows the
            // existing events catalogue, so a paid fair keeps one order book and one
            // gate-scan flow instead of a parallel one nobody reconciles.
            $table->foreignId('ticket_event_id')->nullable()->constrained('booking_events')->nullOnDelete();

            $table->string('hero_image_url', 500)->nullable();
            $table->string('theme_color', 9)->default('#C8102E');
            $table->string('entry_note', 200)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('website', 300)->nullable();

            $table->json('highlights')->nullable();
            $table->json('facilities')->nullable();
            $table->json('travel')->nullable();
            $table->json('faq')->nullable();

            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('views_count')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'starts_at']);
            $table->index(['status', 'is_featured']);
        });

        Schema::create('expo_halls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_event_id')->constrained('expo_events')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 120);
            $table->string('name_myanmar', 160)->nullable();
            $table->text('description')->nullable();

            $table->string('map_image_url', 500)->nullable();
            // The coordinate space the booth rectangles are authored against, which is
            // the natural size of the plan image. One number pair per hall means the
            // same booth data renders at any screen width.
            $table->unsignedSmallInteger('map_width')->default(1000);
            $table->unsignedSmallInteger('map_height')->default(700);

            $table->unsignedTinyInteger('position')->default(0);
            $table->string('color', 9)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['expo_event_id', 'code']);
            $table->index(['expo_event_id', 'position']);
        });

        Schema::create('expo_exhibitors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_event_id')->constrained('expo_events')->cascadeOnDelete();
            $table->string('code', 40)->nullable();
            $table->string('name', 160);
            $table->string('name_myanmar', 191)->nullable();
            $table->string('legal_name', 191)->nullable();

            $table->string('country', 80)->default('Myanmar');
            $table->string('country_code', 3)->default('MM');
            $table->string('region', 120)->nullable();
            $table->string('sector', 80)->default('other');
            $table->json('sectors')->nullable();

            $table->string('summary', 500)->nullable();
            $table->text('description')->nullable();
            $table->json('products')->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->json('images')->nullable();

            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_messenger', 80)->nullable();
            $table->string('website', 300)->nullable();
            $table->string('facebook', 300)->nullable();

            // A booth lists an exhibitor; only a fair that also runs the vendor
            // directory needs a business account behind it.
            $table->unsignedBigInteger('business_id')->nullable();

            $table->boolean('is_featured')->default(false);
            $table->boolean('is_verified')->default(false);
            $table->unsignedInteger('views_count')->default(0);
            $table->unsignedInteger('interests_count')->default(0);
            $table->string('status', 20)->default('published');
            $table->timestamps();

            $table->unique(['expo_event_id', 'code']);
            $table->index(['expo_event_id', 'status']);
            $table->index(['expo_event_id', 'sector']);
            $table->index(['expo_event_id', 'country_code']);
        });

        Schema::create('expo_booths', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_hall_id')->constrained('expo_halls')->cascadeOnDelete();
            // Denormalised so the floor plan, the directory and the analytics all filter
            // by fair without walking up through the hall on every query.
            $table->foreignId('expo_event_id')->constrained('expo_events')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('label', 120)->nullable();
            $table->string('kind', 20)->default('standard');
            $table->decimal('size_sqm', 6, 1)->nullable();

            $table->unsignedSmallInteger('pos_x')->default(0);
            $table->unsignedSmallInteger('pos_y')->default(0);
            $table->unsignedSmallInteger('pos_w')->default(40);
            $table->unsignedSmallInteger('pos_h')->default(40);

            $table->string('zone', 60)->nullable();
            $table->foreignId('expo_exhibitor_id')->nullable()->constrained('expo_exhibitors')->nullOnDelete();

            $table->unsignedBigInteger('rent_amount')->nullable();
            $table->string('rent_currency', 3)->default('MMK');
            $table->string('staff_note', 200)->nullable();
            $table->string('status', 20)->default('available');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['expo_hall_id', 'code']);
            $table->index(['expo_event_id', 'status']);
            $table->index(['expo_event_id', 'kind']);
            $table->index('expo_exhibitor_id');
        });

        Schema::create('expo_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_event_id')->constrained('expo_events')->cascadeOnDelete();
            $table->foreignId('expo_hall_id')->nullable()->constrained('expo_halls')->nullOnDelete();
            $table->string('title', 191);
            $table->string('title_myanmar', 191)->nullable();
            $table->text('description')->nullable();
            $table->string('kind', 20)->default('seminar');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('speaker', 160)->nullable();
            $table->string('speaker_org', 160)->nullable();
            // What the room is spoken in, and what headsets carry. A China-Myanmar fair
            // runs three languages and an attendee wants to know before they sit down.
            $table->string('language', 10)->default('my');
            $table->json('interpretation')->nullable();
            $table->string('room', 80)->nullable();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->boolean('registration_required')->default(false);
            $table->string('status', 20)->default('published');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['expo_event_id', 'starts_at']);
            $table->index(['expo_event_id', 'kind']);
        });

        Schema::create('expo_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_event_id')->constrained('expo_events')->cascadeOnDelete();
            $table->string('title', 191);
            $table->string('title_myanmar', 191)->nullable();
            $table->text('body');
            $table->text('body_myanmar')->nullable();
            $table->string('kind', 20)->default('info');
            $table->boolean('is_pinned')->default(false);
            $table->boolean('is_urgent')->default(false);
            $table->dateTime('published_at')->nullable();
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['expo_event_id', 'published_at']);
        });

        /**
         * Where visitors went, kept as a counter table rather than a per-visit audit
         * row with a timestamp to parse: an organiser asks for booths by hour on the
         * day, and grouping a date plus an hour column is what makes that a single
         * indexed read on a busy hall floor.
         */
        Schema::create('expo_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_event_id')->constrained('expo_events')->cascadeOnDelete();
            $table->string('target_kind', 20)->default('page');
            $table->unsignedBigInteger('target_id')->nullable();
            $table->foreignId('expo_hall_id')->nullable()->constrained('expo_halls')->nullOnDelete();
            $table->foreignId('expo_booth_id')->nullable()->constrained('expo_booths')->nullOnDelete();
            $table->foreignId('expo_exhibitor_id')->nullable()->constrained('expo_exhibitors')->nullOnDelete();
            $table->string('entry', 20)->default('web');
            $table->string('source', 60)->nullable();
            $table->string('visitor_token', 64)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('visit_date');
            $table->unsignedTinyInteger('visit_hour');
            $table->timestamp('created_at')->nullable();

            $table->index(['expo_event_id', 'visit_date', 'visit_hour'], 'expo_visits_hourly_index');
            $table->index(['expo_booth_id', 'visit_date'], 'expo_visits_booth_index');
            $table->index(['expo_exhibitor_id', 'visit_date'], 'expo_visits_exhibitor_index');
        });

        Schema::create('expo_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_event_id')->constrained('expo_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20)->default('scanner');
            $table->string('note', 160)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['expo_event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expo_staff');
        Schema::dropIfExists('expo_visits');
        Schema::dropIfExists('expo_announcements');
        Schema::dropIfExists('expo_sessions');
        Schema::dropIfExists('expo_booths');
        Schema::dropIfExists('expo_exhibitors');
        Schema::dropIfExists('expo_halls');
        Schema::dropIfExists('expo_events');
    }
};
