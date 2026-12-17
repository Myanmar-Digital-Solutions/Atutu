<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The counters behind every number a workspace hands out.
 *
 * A document, a payment and a ticket each need a running number that is unique
 * per workspace and never reused. Deriving it from the rows already stored is
 * both slow (every number has to be read back) and wrong under concurrency: two
 * requests compute the same highest number and one of them dies on the unique
 * index. A counter row allocated with a row lock settles it in one write, and
 * because the counter never goes down, voiding or deleting a document cannot
 * hand its number to the next one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('suite_sequences')) {
            Schema::connection('business')->create('suite_sequences', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('key', 80);
                $table->unsignedBigInteger('current')->default(0);
                $table->timestamps();

                $table->unique(['workspace_id', 'key']);
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('suite_sequences');
    }
};
