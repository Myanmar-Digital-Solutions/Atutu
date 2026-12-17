<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The micro-gig board: same-day work for a stated wage, posted by any member.
 *
 * A job is small enough that neither side wants an invoice, but the worker still
 * needs to know the money exists before turning up. So the poster funds the whole
 * wage bill into the gig clearing account when the job goes live, each accepted
 * worker is paid out of that hold when the work is confirmed, and whatever is left
 * — an unfilled slot, a cancelled job — goes back to the poster.
 *
 * `gigs.escrow_amount` is what was held, `gig_applications.payout_amount` what each
 * worker actually took, so the remainder is always derivable and never paid twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gigs')) {
            Schema::create('gigs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('poster_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('title', 160);
                $table->text('description')->nullable();
                $table->string('category', 32);
                $table->string('area', 160)->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->unsignedBigInteger('wage_amount');
                $table->char('wage_currency', 3)->default('ATT');
                $table->string('wage_unit', 12)->default('job');
                $table->unsignedTinyInteger('duration_hours')->nullable();
                $table->unsignedTinyInteger('slots')->default(1);
                $table->unsignedTinyInteger('filled_slots')->default(0);
                $table->date('duty_on');
                $table->time('starts_at')->nullable();
                $table->string('status', 16)->default('open');
                $table->unsignedBigInteger('escrow_amount')->default(0);
                $table->unsignedBigInteger('released_amount')->default(0);
                $table->unsignedBigInteger('refunded_amount')->default(0);
                $table->string('escrow_status', 16)->default('none');
                $table->foreignId('escrow_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 280)->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->string('close_reason', 280)->nullable();
                $table->unsignedTinyInteger('ratings_count')->default(0);
                $table->unsignedSmallInteger('rating_total')->default(0);
                $table->timestamps();

                $table->index(['status', 'duty_on']);
                $table->index(['category', 'status']);
                $table->index(['poster_user_id', 'status']);
                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('gig_applications')) {
            Schema::create('gig_applications', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('gig_id')->constrained('gigs')->cascadeOnDelete();
                $table->foreignId('worker_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('message', 500)->nullable();
                $table->string('status', 16)->default('submitted');
                $table->unsignedBigInteger('payout_amount')->default(0);
                $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
                $table->timestamp('accepted_at')->nullable();
                $table->timestamp('work_done_at')->nullable();
                $table->timestamp('released_at')->nullable();
                $table->unsignedTinyInteger('rating')->nullable();
                $table->string('rating_note', 280)->nullable();
                $table->timestamps();

                $table->unique(['gig_id', 'worker_user_id']);
                $table->index(['worker_user_id', 'status']);
                $table->index(['gig_id', 'status']);
                $table->index(['status', 'work_done_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gig_applications');
        Schema::dropIfExists('gigs');
    }
};
