<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A clip is only a livelihood if the money behind it is written down.
 *
 * `short_tips` is money a viewer chose to send: it moves fan wallet → creator wallet
 * through the same double-entry legs every other transfer uses, so a tip is auditable
 * against both balances and the platform's cut is a row, not a rumour.
 *
 * `short_play_bonuses` is the opposite direction — the platform paying a creator for
 * attention a clip held. That money is never minted: each entry is settled out of the
 * platform revenue account and stays `pending` when that account cannot cover it, so
 * the payout ceiling is real advertising income rather than an inflation target.
 *
 * A bonus is only accrued for a signed-in viewer who finished the clip, one bonus per
 * viewer per clip per day (`short_id`/`viewer_id`/`bonus_day`). An anonymous ping has
 * nobody to pay, and an unattributable play is exactly what a farm would generate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('short_tips', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('short_id')->nullable()->constrained('shorts')->nullOnDelete();
            $table->foreignId('creator_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('fan_id')->constrained('users')->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->bigInteger('fee')->default(0);
            $table->bigInteger('net_amount');
            $table->string('currency', 3);
            $table->string('message', 255)->nullable();
            $table->boolean('anonymous')->default(false);
            $table->foreignId('out_transaction_id')->nullable()
                ->constrained('wallet_transactions')->nullOnDelete();
            $table->foreignId('in_transaction_id')->nullable()
                ->constrained('wallet_transactions')->nullOnDelete();
            $table->timestamps();

            $table->index(['creator_id', 'created_at'], 'short_tips_creator_index');
            $table->index(['short_id', 'created_at'], 'short_tips_clip_index');
            $table->index(['fan_id', 'created_at'], 'short_tips_fan_index');
        });

        Schema::create('short_play_bonuses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('short_id')->nullable()->constrained('shorts')->nullOnDelete();
            $table->foreignId('view_event_id')->unique()->constrained('short_view_events')->cascadeOnDelete();
            $table->foreignId('viewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('bonus_day')->nullable();
            $table->bigInteger('amount');
            $table->string('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('wallet_transaction_id')->nullable()
                ->constrained('wallet_transactions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['short_id', 'viewer_id', 'bonus_day'], 'short_play_bonuses_dedupe_unique');
            $table->index(['user_id', 'created_at'], 'short_play_bonuses_creator_index');
            $table->index(['status', 'id'], 'short_play_bonuses_backlog_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('short_play_bonuses');
        Schema::dropIfExists('short_tips');
    }
};
