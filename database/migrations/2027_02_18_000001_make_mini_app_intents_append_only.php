<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `mini_app_intents` is the platform's attempt log: every cross-app call gets its
 * own row, including the ones that were refused. A unique index on
 * `idempotency_key` contradicted that, because a retry or a key reused for another
 * capability had to overwrite the row the first call left behind — silently
 * rewriting the audit trail of a money movement, or crashing on the constraint.
 *
 * Idempotency is still honoured: the broker replays the latest succeeded row for a
 * key and refuses a key that stands for a different operation. Concurrency is held
 * by the per-key lock, not by this index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mini_app_intents', function (Blueprint $table): void {
            $table->dropUnique('mini_app_intent_idempotency_unique');
            $table->index('idempotency_key', 'mini_app_intent_key_index');
        });
    }

    public function down(): void
    {
        Schema::table('mini_app_intents', function (Blueprint $table): void {
            $table->dropIndex('mini_app_intent_key_index');
            $table->unique('idempotency_key', 'mini_app_intent_idempotency_unique');
        });
    }
};
