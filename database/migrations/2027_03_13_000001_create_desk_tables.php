<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The servicing side of the suite: what customers report, who works on it, and
 * how long it took.
 *
 * A ticket is a conversation with one requester, and the requester is a Books
 * contact — one contact book, not two that drift apart. Replies and private
 * notes hang off the ticket as threads; nothing here touches the ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('desk_tickets')) {
            return;
        }

        Schema::connection('business')->create('desk_tickets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('number', 20);
            $table->foreignId('party_id')->constrained('accounting_parties')->restrictOnDelete();
            $table->string('subject', 200);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('priority', 20)->default('medium');
            $table->string('channel', 20)->default('web');
            $table->unsignedBigInteger('assignee_member_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->dateTime('first_response_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->text('resolution')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'priority']);
            $table->index(['workspace_id', 'due_at']);
            $table->index(['workspace_id', 'assignee_member_id']);
            $table->index('party_id');
            $table->index('created_by');
            $table->index('assignee_member_id');
        });

        Schema::connection('business')->create('desk_threads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('ticket_id')->constrained('desk_tickets')->cascadeOnDelete();
            $table->string('kind', 20)->default('reply');
            $table->unsignedBigInteger('author_member_id')->nullable();
            $table->text('body');
            $table->timestamps();

            $table->index(['ticket_id', 'kind']);
            $table->index(['workspace_id', 'created_at']);
            $table->index('author_member_id');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('desk_threads');
        Schema::connection('business')->dropIfExists('desk_tickets');
    }
};
