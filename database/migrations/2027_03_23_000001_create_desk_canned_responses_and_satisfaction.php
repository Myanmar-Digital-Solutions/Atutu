<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two halves of an answer the desk keeps.
 *
 * A support team writes the same paragraph over and over, and the shop has no way
 * to learn from it: nothing records what was said, so nothing shows which answer
 * earns its keep. A canned response is that paragraph once, with a shortcut to
 * type and a tally of how often it was sent. And the ticket closes with no word
 * from the customer about whether it worked — a resolved flag says the desk moved
 * on, not that the problem went away. Three columns on the ticket are the verdict
 * the customer gives, which is the only number a shop cannot argue with.
 *
 * The rating is deliberately nullable and the tally deliberately not an average of
 * everything: an unanswered ticket is not a unhappy customer, and a shop that only
 * counts the answers it got has been told so in the reply rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('desk_tickets')) {
            return;
        }

        if (! Schema::hasTable('desk_canned_responses')) {
            Schema::create('desk_canned_responses', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('title', 120);

                // The letters an agent types in the reply box to call the answer up.
                // Optional, because most answers are found by reading their titles.
                $table->string('code', 24)->nullable();

                $table->text('body');
                $table->string('kind', 20)->default('reply');
                $table->unsignedInteger('uses')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->timestamps();

                $table->index(['workspace_id', 'title']);
                $table->unique(['workspace_id', 'code']);
            });
        }

        $columns = [
            'satisfaction_rating' => function (Blueprint $table): void {
                $table->unsignedTinyInteger('satisfaction_rating')->nullable();
            },
            'satisfaction_comment' => function (Blueprint $table): void {
                $table->string('satisfaction_comment', 500)->nullable();
            },
            'satisfaction_at' => function (Blueprint $table): void {
                $table->dateTime('satisfaction_at')->nullable();
            },
        ];

        foreach ($columns as $column => $define) {
            if (Schema::hasColumn('desk_tickets', $column)) {
                continue;
            }

            Schema::table('desk_tickets', function (Blueprint $table) use ($define): void {
                $define($table);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('desk_tickets')) {
            return;
        }

        $columns = array_values(array_filter(
            ['satisfaction_rating', 'satisfaction_comment', 'satisfaction_at'],
            static fn (string $column): bool => Schema::hasColumn('desk_tickets', $column),
        ));

        if ($columns !== []) {
            Schema::table('desk_tickets', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }

        Schema::dropIfExists('desk_canned_responses');
    }
};
