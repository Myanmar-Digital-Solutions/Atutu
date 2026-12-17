<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What a document says, who it was said to, and when the books asked again.
 *
 * Zoho Books keeps three things Books has no place for today: the wording a
 * document is sent out in, the record that it was sent at all, and a reminder
 * that runs on its own. They are separate because they fail separately — an
 * unsent email is not a wrong invoice, and a reminder that fired twice is a
 * different mistake from a template that reads badly.
 *
 * `accounting_document_templates` holds only wording. A template never carries a
 * number, a total or a contact, because those are the document's answer; the
 * merge fields here are read off the document when it is sent.
 *
 * `accounting_document_events` is the append-only log. It records what left the
 * building and whether the post office took it, so a merchant can prove an
 * invoice was emailed without trusting a mailbox they cannot see into. A failed
 * send is still an event: the absence of a message is exactly what a dispute
 * turns on.
 *
 * `template_id`, `reminded_at` and `reminder_count` sit on the document because
 * which wording a customer was sent is a fact about that document, not about the
 * template. The last reminder and its tally sit there for the same reason: a
 * schedule that fires twice in one night, or never stops, is a schedule that
 * cannot see what it has already done.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_document_templates')) {
            Schema::connection('business')->create('accounting_document_templates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('name', 80);
                // invoice | estimate | bill | retainer | expense | any — which
                // documents may be sent in this wording.
                $table->string('kind', 20)->default('any');
                $table->string('subject', 200)->nullable();
                $table->text('greeting')->nullable();
                $table->text('body')->nullable();
                $table->text('terms')->nullable();
                $table->text('footer')->nullable();
                // How the printed page is laid out: classic | modern | minimal.
                $table->string('layout', 12)->default('classic');
                $table->string('paper_size', 10)->default('a4');
                // A document sent without saying which template still has to pick
                // one, and the merchant's default is the honest answer.
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                // The wording a reminder uses: short, and never the invoice note.
                $table->string('reminder_subject', 200)->nullable();
                $table->text('reminder_body')->nullable();
                // Manners, not accounting: how early the first nudge may come, how
                // often a late one repeats, and when to stop. They live with the
                // wording because chasing someone is part of how it is said.
                $table->unsignedTinyInteger('remind_before')->default(0);
                $table->unsignedTinyInteger('remind_every')->default(7);
                $table->unsignedTinyInteger('reminders_max')->default(2);
                $table->timestamps();

                $table->unique(['workspace_id', 'name'], 'accounting_doc_templates_ws_name_unique');
                $table->index(['workspace_id', 'kind']);
                $table->index(['workspace_id', 'is_active']);
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_document_events')) {
            Schema::connection('business')->create('accounting_document_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->unsignedBigInteger('document_id');
                $table->unsignedBigInteger('template_id')->nullable();
                // issued | sent | emailed | reminded | viewed | printed | paid | voided
                $table->string('kind', 20);
                // desk | email | portal | print — how it happened.
                $table->string('channel', 10)->default('desk');
                $table->string('to', 160)->nullable();
                $table->string('subject', 200)->nullable();
                $table->text('body')->nullable();
                // pending | sent | failed — a send is only finished when the mail
                // server has taken it, and a failure has to be readable.
                $table->string('status', 10)->default('sent');
                $table->string('error', 255)->nullable();
                // Kept as a bare id: the person who pressed send lives in the
                // platform database, and no business table reaches across it.
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->index(['document_id', 'id']);
                $table->index(['workspace_id', 'kind']);
                $table->index(['workspace_id', 'sent_at']);
                $table->index('created_by');
            });
        }

        if (Schema::connection('business')->hasTable('accounting_documents')) {
            Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
                if (! Schema::connection('business')->hasColumn('accounting_documents', 'template_id')) {
                    $table->foreignId('template_id')->nullable()->after('paid_account_id')
                        ->constrained('accounting_document_templates')->nullOnDelete();
                }

                // When the schedule last nagged, and how many times it has been
                // allowed to. Without both, a nightly command either fires twice
                // on the same day or never stops.
                if (! Schema::connection('business')->hasColumn('accounting_documents', 'reminded_at')) {
                    $table->timestamp('reminded_at')->nullable()->after('mailed_at');
                }

                if (! Schema::connection('business')->hasColumn('accounting_documents', 'reminder_count')) {
                    $table->unsignedTinyInteger('reminder_count')->default(0)->after('reminded_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('business')->hasTable('accounting_documents')
            && Schema::connection('business')->hasColumn('accounting_documents', 'template_id')) {
            Schema::connection('business')->table('accounting_documents', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('template_id');
                $table->dropColumn(['reminded_at', 'reminder_count']);
            });
        }

        Schema::connection('business')->dropIfExists('accounting_document_events');
        Schema::connection('business')->dropIfExists('accounting_document_templates');
    }
};
