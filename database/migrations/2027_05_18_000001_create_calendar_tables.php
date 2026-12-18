<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The calendar vertical: the days the country stops, the days the almanac's own
 * reckoning needs a correction, and the entries a person or a workspace puts on a date.
 *
 * Two of these three tables exist because a computed answer is not always the printed
 * one. `BurmeseCalendar` derives the lunar month and day from the moon and the sun, and
 * that agrees with the printed almanac on the great majority of days; the Myanmar
 * Calendar Advisory Board however proclaims each year's intercalation and its Thingyan
 * dates without publishing a formula, so an override row has to be able to outrank the
 * arithmetic rather than the arithmetic being wrong forever. A holiday is the same kind
 * of fact in the other direction: no amount of astronomy says 4 January is Armed Forces
 * Day, so holidays are data an operator keeps, with a rule string only as a hint about
 * why that date was chosen.
 *
 * These are platform tables, not suite tables. `calendar_events` is the exception that
 * carries `workspace_id`, because a business closes its own doors on its own days, and
 * the row still reads with a null workspace for a personal entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->unsignedSmallInteger('year');

            $table->string('name', 160);
            $table->string('name_myanmar', 191)->nullable();
            $table->text('description')->nullable();

            // public = a national day off, religious = observed on a lunar date,
            // national = commemorated without a closure, workday = a declared working
            // day that cancels a weekend, observance = kept but not closed for.
            $table->string('kind', 24)->default('public');
            $table->boolean('closed')->default(true);

            // Why this date, so a reader can tell a fixed anniversary from a moved one:
            // "gregorian:01-04", "lunar:tagu/waxing/15", "easter:-45", "proclaimed".
            $table->string('rule', 80)->nullable();
            $table->unsignedSmallInteger('weekday_shift')->default(0);
            $table->json('regions')->nullable();

            $table->string('source', 24)->default('platform');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['date', 'name']);
            $table->index(['year', 'date']);
            $table->index('kind');
        });

        Schema::create('calendar_overrides', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->unsignedSmallInteger('year')->nullable();

            // Each field is optional: a row may correct only the day number, or only the
            // month name, and everything else keeps coming from the computation.
            $table->string('month_key', 24)->nullable();
            $table->boolean('intercalary')->nullable();
            $table->string('half', 12)->nullable();
            $table->unsignedTinyInteger('lunar_day')->nullable();
            $table->date('new_year_date')->nullable();

            $table->string('note', 300)->nullable();
            $table->string('source', 24)->default('advisory_board');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('year');
        });

        Schema::create('calendar_events', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 36)->unique();

            $table->string('title', 200);
            $table->string('title_myanmar', 255)->nullable();
            $table->text('description')->nullable();

            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('all_day')->default(false);
            $table->string('timezone', 64)->default('Asia/Yangon');
            $table->date('recurrence_until')->nullable();
            $table->string('recurrence', 40)->nullable();

            // task, meeting, shift, errand, milestone, closure. The verticals that own a
            // deadline are not repeated here: they are folded in by ActivityFeed from the
            // rows they already keep, tagged with source_type and source_id.
            $table->string('kind', 24)->default('task');
            $table->string('status', 24)->default('pending');
            $table->unsignedTinyInteger('priority')->default(0);
            $table->string('color', 9)->nullable();

            $table->string('location', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            // Null workspace with a user is a personal entry; a workspace row is a desk
            // entry every member of that suite sees. Both are readable without one.
            $table->foreignId('workspace_id')->nullable()->constrained('suite_workspaces')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();

            // The record this event was folded out of, so a calendar chip can open the
            // delivery, the ride or the loan it came from instead of a copy of it.
            $table->string('source_type', 120)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['workspace_id', 'starts_at']);
            $table->index(['user_id', 'starts_at']);
            $table->index(['starts_at', 'ends_at']);
            $table->index(['source_type', 'source_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_events');
        Schema::dropIfExists('calendar_overrides');
        Schema::dropIfExists('calendar_holidays');
    }
};
