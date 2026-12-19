<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Meetup vertical: interest groups, the events their organisers schedule, who is
 * coming to each one, and the discussion that keeps a group alive between events.
 *
 * Two shapes are deliberately *not* built here. Direct messaging between attendees
 * borrows the platform's conversations (`chat.share`), and a paid ticket borrows the
 * events catalogue (`booking_events`) the same way the expo vertical does — one order
 * book, not a parallel one nobody reconciles.
 *
 * A response is one row per member per event rather than a status log: the going list,
 * the waitlist position and the "save for later" bookmark all describe the same
 * relationship, and folding them into one unique row is what makes "events I care
 * about" a single indexed query instead of a union.
 *
 * Coordinates are stored because discovery is geographic — a member asks what is
 * happening near them — unlike an expo floor plan, which has no usable lat/lng.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetup_groups', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('name', 160);
            $table->string('name_myanmar', 191)->nullable();
            $table->text('about')->nullable();

            // The interest the group exists for, from MeetupCategories: a fixed list keeps
            // browsing and recommendations honest without a taxonomy to administer.
            $table->string('category', 60);
            $table->json('tags')->nullable();

            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();

            // A private group is discoverable by link only; a moderated one holds new
            // membership until an organiser approves it.
            $table->string('visibility', 20)->default('public');
            $table->string('join_policy', 20)->default('open');
            $table->string('post_policy', 20)->default('members');

            $table->string('city', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('timezone', 64)->default('Asia/Yangon');

            // A disk path or an absolute URL; the payload resolves either one, same as a
            // lost-and-found photo.
            $table->string('cover_image', 500)->nullable();
            $table->string('theme_color', 9)->default('#E5484D');

            $table->unsignedInteger('members_count')->default(0);
            $table->unsignedInteger('events_count')->default(0);
            $table->unsignedInteger('views_count')->default(0);
            $table->boolean('is_featured')->default(false);

            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['status', 'category']);
            $table->index(['status', 'members_count']);
        });

        Schema::create('meetup_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('meetup_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // `pending` covers both halves of the same queue — a request the member made
            // and an invite an organiser sent — because the organiser's screen is one list.
            $table->string('role', 20)->default('member');
            $table->string('status', 20)->default('active');
            $table->string('invite_source', 20)->nullable();
            $table->string('message', 300)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();

            $table->unique(['group_id', 'user_id']);
            $table->index(['user_id', 'status']);
            $table->index(['group_id', 'status', 'role']);
        });

        Schema::create('meetup_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('meetup_groups')->cascadeOnDelete();
            $table->foreignId('organizer_user_id')->constrained('users')->cascadeOnDelete();

            $table->string('title', 200);
            $table->string('title_myanmar', 255)->nullable();
            $table->text('description')->nullable();
            $table->string('category', 60)->nullable();

            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->string('timezone', 64)->default('Asia/Yangon');

            // Online events are first class: the host posts a link and no place exists.
            $table->string('mode', 20)->default('in_person');
            $table->string('online_url', 500)->nullable();
            $table->string('venue_name', 200)->nullable();
            $table->string('venue_address', 255)->nullable();
            $table->string('city', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            $table->unsignedSmallInteger('capacity')->nullable();
            $table->unsignedSmallInteger('attendees_count')->default(0);
            $table->unsignedSmallInteger('interested_count')->default(0);
            $table->unsignedSmallInteger('waitlist_count')->default(0);
            // Extra people beyond the member themselves, so 0 is "come alone" — the door policy
            // a running club wants by default, and the number the RSVP screen counts from.
            $table->unsignedSmallInteger('max_guests_per_member')->default(0);

            $table->string('cover_image', 500)->nullable();
            $table->string('contact_note', 300)->nullable();
            $table->boolean('is_featured')->default(false);

            // A paid gathering points at the ticketing catalogue instead of keeping its own
            // order book, exactly as the expo vertical does.
            $table->foreignId('ticket_event_id')->nullable()->constrained('booking_events')->nullOnDelete();

            $table->string('status', 20)->default('published');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 300)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'starts_at']);
            $table->index(['group_id', 'status', 'starts_at']);
            $table->index(['city', 'status', 'starts_at']);
        });

        Schema::create('meetup_event_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('meetup_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            $table->string('status', 20)->default('interested');
            // A bookmark is not a commitment, but it belongs to the same row: one member's
            // relationship to one event, so "my list" never unions two tables.
            $table->boolean('is_saved')->default(false);
            $table->unsignedTinyInteger('guests')->default(0);
            $table->string('note', 300)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
            $table->index(['user_id', 'is_saved']);
            $table->index(['event_id', 'status']);
        });

        Schema::create('meetup_posts', function (Blueprint $table) {
            $table->id();

            // A post hangs off a group wall or off one event's thread. Both are nullable so
            // the moderation surface is one table, with exactly one side set.
            $table->foreignId('group_id')->nullable()->constrained('meetup_groups')->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained('meetup_events')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('meetup_posts')->cascadeOnDelete();
            $table->foreignId('author_user_id')->constrained('users')->cascadeOnDelete();

            $table->text('body');
            $table->json('media')->nullable();
            $table->unsignedSmallInteger('reactions_count')->default(0);
            $table->boolean('is_pinned')->default(false);

            // Kept rather than deleted when a moderator removes it, so the replies still
            // render their parent and the removal is auditable.
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['group_id', 'parent_id', 'created_at']);
            $table->index(['event_id', 'parent_id', 'created_at']);
        });

        Schema::create('meetup_post_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('meetup_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('reaction', 20)->default('like');
            $table->timestamps();

            $table->unique(['post_id', 'user_id', 'reaction']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meetup_post_reactions');
        Schema::dropIfExists('meetup_posts');
        Schema::dropIfExists('meetup_event_responses');
        Schema::dropIfExists('meetup_events');
        Schema::dropIfExists('meetup_group_members');
        Schema::dropIfExists('meetup_groups');
    }
};
