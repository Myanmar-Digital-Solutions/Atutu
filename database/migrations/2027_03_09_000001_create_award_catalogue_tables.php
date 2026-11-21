<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An awards edition is a thing with a life of its own: nominees are proposed for
 * weeks, the fan vote runs in rounds, a jury scores in parallel and the winners stay
 * sealed until the presenter reads the envelope. None of that fits inside the event
 * row, which only knows when the hall opens.
 *
 * The edition points at an event instead of replacing it, so one night keeps a single
 * date, venue and ticket sales story while the award machinery hangs off it.
 *
 * `reveal_at` and the sealed-result columns exist because the drama of a ceremony is
 * that nobody public knows the answer early. A winner written straight onto a nominee
 * row would be readable the moment the API serialized it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('award_editions', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('title', 160);
            $table->string('title_myanmar', 160)->nullable();
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('year');
            $table->string('edition_of', 80)->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->foreignId('booking_event_id')->nullable()->constrained('booking_events')->nullOnDelete();
            $table->string('host_name', 160)->nullable();
            $table->string('broadcaster_name', 160)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('timezone', 64)->default('Asia/Yangon');
            $table->string('status', 20)->default('draft');
            $table->dateTime('nomination_starts_at')->nullable();
            $table->dateTime('nomination_ends_at')->nullable();
            $table->dateTime('voting_starts_at')->nullable();
            $table->dateTime('voting_ends_at')->nullable();
            $table->dateTime('reveal_at')->nullable();
            $table->text('rules')->nullable();
            $table->boolean('allow_member_nominations')->default(false);
            $table->unsignedSmallInteger('max_nominations_per_member')->default(5);
            // Boost revenue is held in award_clearing until the organizer is paid out,
            // exactly like ticket sales, so `settled_at` is what makes that idempotent.
            $table->unsignedBigInteger('boost_revenue')->default(0);
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'voting_ends_at'], 'award_editions_vote_index');
            $table->index(['status', 'year'], 'award_editions_year_index');
        });

        Schema::create('award_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_edition_id')->constrained('award_editions')->cascadeOnDelete();
            $table->string('slug', 140);
            $table->string('name', 160);
            $table->string('name_myanmar', 160)->nullable();
            $table->text('description')->nullable();
            $table->string('icon', 40)->nullable();
            $table->unsignedTinyInteger('position')->default(0);
            $table->unsignedTinyInteger('max_nominees')->default(10);
            // Fan vote, jury only, or a blend of both weighted in basis points.
            $table->string('judging_mode', 20)->default('fan_vote');
            $table->unsignedSmallInteger('jury_weight_bps')->default(0);
            $table->string('status', 20)->default('published');
            $table->timestamps();

            $table->unique(['award_edition_id', 'slug'], 'award_categories_edition_slug_unique');
            $table->index(['award_edition_id', 'status', 'position'], 'award_categories_order_index');
        });

        Schema::create('award_nominees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_category_id')->constrained('award_categories')->cascadeOnDelete();
            // A nominee is normally an artist that already exists as a vendor, so the
            // award page and their records, tips and merch stay one identity.
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 160);
            $table->string('name_myanmar', 160)->nullable();
            $table->string('work_title', 200)->nullable();
            $table->string('work_url', 500)->nullable();
            $table->string('representative_name', 160)->nullable();
            $table->text('bio')->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->unsignedTinyInteger('position')->default(0);
            $table->string('status', 20)->default('shortlisted');
            // Denormalised so a ballot renders without a SUM over the vote ledger.
            $table->unsignedInteger('votes_count')->default(0);
            $table->unsignedInteger('nominations_count')->default(0);
            $table->decimal('jury_score', 7, 2)->default(0);
            $table->timestamps();

            $table->index(['award_category_id', 'status', 'position'], 'award_nominees_ballot_index');
            $table->index('vendor_id', 'award_nominees_vendor_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('award_nominees');
        Schema::dropIfExists('award_categories');
        Schema::dropIfExists('award_editions');
    }
};
