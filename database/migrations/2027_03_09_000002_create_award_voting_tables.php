<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Voting in an awards show is a ledger, not a counter.
 *
 * `award_votes` records each cast as a row carrying who, which nominee, how many
 * votes the action was worth and whether it was free, paid for or a jury ballot. The
 * published tally is a denormalised sum, so a dispute about tonight's result is
 * answered by replaying rows rather than by trusting a number.
 *
 * The unique index on (round, member, nominee, source, vote_day) is the whole free-vote
 * allowance rule expressed in the database. `vote_day` is only set for free votes, and
 * because SQL indexes let any number of NULLs through, paid boosts stay unconstrained
 * there without needing a second table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('award_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_edition_id')->constrained('award_editions')->cascadeOnDelete();
            $table->foreignId('award_category_id')->nullable()->constrained('award_categories')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('kind', 20)->default('vote');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->unsignedSmallInteger('free_votes_per_member')->default(1);
            $table->unsignedTinyInteger('free_votes_per_day')->default(0);
            $table->boolean('boost_allowed')->default(true);
            $table->unsignedSmallInteger('max_boost_per_member')->default(0);
            $table->unsignedInteger('votes_per_att')->default(1);
            $table->unsignedSmallInteger('weight_multiplier')->default(1);
            $table->string('status', 20)->default('open');
            $table->timestamp('results_locked_at')->nullable();
            $table->timestamp('revealed_at')->nullable();
            $table->timestamps();

            $table->index(['award_edition_id', 'kind', 'status'], 'award_rounds_kind_index');
            $table->index(['award_category_id', 'status'], 'award_rounds_category_index');
        });

        Schema::create('award_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_round_id')->constrained('award_rounds')->cascadeOnDelete();
            $table->foreignId('award_nominee_id')->constrained('award_nominees')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 12)->default('free');
            $table->unsignedInteger('weight')->default(1);
            $table->unsignedBigInteger('amount_paid')->default(0);
            $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
            $table->date('vote_day')->nullable();
            $table->string('idempotency_key', 80)->nullable();
            // Fraud evidence, not identity: the device handle and a salted address
            // hash let a reviewer spot a vote farm without storing anyone's IP.
            $table->string('device_label', 80)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(
                ['award_round_id', 'user_id', 'award_nominee_id', 'source', 'vote_day'],
                'award_votes_free_allowance_unique',
            );
            // Scoped to the member because two clients can independently invent the
            // same key; only one ballot per key per member is a duplicate.
            $table->unique(['user_id', 'idempotency_key'], 'award_votes_idempotency_unique');
            $table->index(['award_nominee_id', 'source'], 'award_votes_tally_index');
            $table->index(['award_round_id', 'user_id'], 'award_votes_member_index');
            $table->index('ip_hash', 'award_votes_ip_hash_index');
        });

        Schema::create('award_jury_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_round_id')->constrained('award_rounds')->cascadeOnDelete();
            $table->foreignId('award_nominee_id')->constrained('award_nominees')->cascadeOnDelete();
            $table->foreignId('juror_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('score', 6, 2);
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['award_round_id', 'award_nominee_id', 'juror_id'], 'award_jury_ballot_unique');
            $table->index('award_nominee_id', 'award_jury_scores_nominee_index');
        });

        Schema::create('award_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_edition_id')->constrained('award_editions')->cascadeOnDelete();
            $table->foreignId('award_category_id')->constrained('award_categories')->cascadeOnDelete();
            $table->foreignId('award_nominee_id')->constrained('award_nominees')->cascadeOnDelete();
            $table->foreignId('award_round_id')->nullable()->constrained('award_rounds')->nullOnDelete();
            $table->unsignedTinyInteger('placement')->default(1);
            $table->unsignedInteger('votes_total')->default(0);
            $table->decimal('jury_score', 7, 2)->default(0);
            $table->decimal('final_score', 9, 2)->default(0);
            $table->boolean('is_winner')->default(false);
            // Sealed rows exist in the database but are invisible to every read path
            // until an operator reveals them on stage.
            $table->string('status', 16)->default('sealed');
            $table->foreignId('sealed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revealed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revealed_at')->nullable();
            $table->timestamps();

            $table->unique(['award_category_id', 'award_nominee_id'], 'award_results_category_nominee_unique');
            $table->index(['award_edition_id', 'status'], 'award_results_reveal_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('award_results');
        Schema::dropIfExists('award_jury_scores');
        Schema::dropIfExists('award_votes');
        Schema::dropIfExists('award_rounds');
    }
};
