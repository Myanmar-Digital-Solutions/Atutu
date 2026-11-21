<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * One row per market the engine runs. The world clock is shared so every
         * citizen lives the same hour, which keeps showtimes, tables and shifts
         * coherent. Simulated time is deliberately decoupled from wall-clock time
         * so `sim:day` can replay a full day in one process.
         */
        Schema::create('sim_worlds', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 2)->default('MM');
            $table->timestamp('clock_at');
            $table->unsignedInteger('day_number')->default(1);
            $table->timestamp('last_tick_at')->nullable();
            $table->unsignedBigInteger('ticks_run')->default(0);
            $table->timestamps();

            $table->unique('country_code');
        });

        Schema::create('sim_citizens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('active');
            $table->unsignedInteger('seed');

            // name, age, gender, occupation, profession, traits, home ward, language.
            $table->json('persona');
            // hunger, energy, money, social, leisure, shelter, growth — 0..100.
            $table->json('needs');
            // sleep/shift hours, payday, preferred spending bands.
            $table->json('routine');
            // home lease, current employer, recent entities, favourites.
            $table->json('assets')->nullable();
            // lifetime counters kept so `sim:status` never re-scans the journal.
            $table->json('stats')->nullable();

            $table->timestamp('last_act_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_act_at']);
        });

        Schema::create('sim_employments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_citizen_id')->constrained('sim_citizens')->cascadeOnDelete();
            $table->foreignId('citizen_id')->constrained('sim_citizens')->cascadeOnDelete();
            $table->string('job_title', 80);
            $table->string('profession', 60)->nullable();
            $table->unsignedBigInteger('salary');
            $table->string('currency', 8)->default('ATT');
            $table->string('pay_cycle', 12)->default('monthly');
            $table->json('work_days');
            $table->string('shift_start', 5)->default('09:00');
            $table->string('shift_end', 5)->default('18:00');
            $table->unsignedTinyInteger('work_burn')->default(26);
            $table->timestamp('last_paid_at')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('status', 12)->default('active');
            $table->timestamps();

            $table->index(['citizen_id', 'status']);
            $table->index(['employer_citizen_id', 'status']);
        });

        Schema::create('sim_runs', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 12);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('sim_from')->nullable();
            $table->timestamp('sim_to')->nullable();
            $table->unsignedInteger('ticks')->default(0);
            $table->unsignedInteger('citizens')->default(0);
            $table->unsignedInteger('acted')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedBigInteger('earned')->default(0);
            $table->unsignedBigInteger('spent')->default(0);
            $table->json('stats')->nullable();
            $table->string('note', 190)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['mode', 'started_at']);
        });

        /*
         * The life journal: one row per decision, including the ones that were
         * skipped. Recording refusals is what makes the engine debuggable — an
         * empty run says either "nothing was urgent" or "the catalogue was empty",
         * and only the journal can tell those apart.
         */
        Schema::create('sim_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('citizen_id')->constrained('sim_citizens')->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('sim_runs')->nullOnDelete();
            $table->string('category', 24);
            $table->string('action_key', 64);
            $table->string('module', 40)->nullable();
            $table->string('outcome', 12)->default('acted');
            $table->string('title', 160);
            $table->text('narrative')->nullable();
            $table->bigInteger('amount')->default(0);
            $table->string('currency', 8)->default('ATT');
            $table->string('entity_type', 80)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->foreignId('counterparty_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('score', 8, 3)->nullable();
            $table->unsignedInteger('duration_minutes')->default(0);
            $table->json('needs')->nullable();
            $table->json('metadata')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('sim_at');
            $table->timestamps();

            $table->index(['citizen_id', 'sim_at']);
            $table->index(['category', 'sim_at']);
            $table->index(['outcome', 'sim_at']);
            $table->index(['module', 'sim_at']);
            $table->index(['entity_type', 'entity_id']);
            $table->index(['run_id', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_actions');
        Schema::dropIfExists('sim_runs');
        Schema::dropIfExists('sim_employments');
        Schema::dropIfExists('sim_citizens');
        Schema::dropIfExists('sim_worlds');
    }
};
