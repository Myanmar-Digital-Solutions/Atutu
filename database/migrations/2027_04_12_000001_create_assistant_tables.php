<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The built-in guide answers from this codebase alone, but a person still asks
 * several questions in a row — "who is on leave?", then "how do I approve one?" —
 * and a transcript is what makes the second answer readable after the fact.
 *
 * Two tables, because that is the whole shape of the thing: a thread belongs to
 * one seat in one workspace, and a turn belongs to a thread. What the guide said
 * is kept as the answer it produced (title, figures, the rule behind them) rather
 * than as finished HTML, so a restyle cannot rewrite history.
 *
 * Deliberately absent: the doors an answer offered. A link is decided when the
 * transcript is read, not when it is written, because the plan or the seat's
 * permission may have changed since — and a guide that advertises a button the
 * platform would now refuse is worse than one with no button at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('assistant_threads')) {
            Schema::connection('business')->create('assistant_threads', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                // The seat that started it, not the account: two people in one
                // workspace each keep their own thread. No foreign key — the
                // member rows live with the accounts, on the other connection.
                $table->unsignedBigInteger('member_id')->nullable();
                $table->string('title')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'member_id', 'updated_at']);
            });
        }

        if (! Schema::connection('business')->hasTable('assistant_turns')) {
            Schema::connection('business')->create('assistant_turns', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('thread_id')->constrained('assistant_threads')->cascadeOnDelete();
                $table->unsignedBigInteger('member_id')->nullable();
                $table->string('question', 500);
                // task | definition | data | capabilities — which responder answered.
                $table->string('kind', 24);
                // The HelpCatalog key, or the live intent name, so a drifted answer
                // can be traced back to the entry that produced it.
                $table->string('entry_key', 64)->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['thread_id', 'id']);
                $table->index(['workspace_id', 'entry_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('assistant_turns');
        Schema::connection('business')->dropIfExists('assistant_threads');
    }
};
