<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The front of house of an award night: an entry somebody actually files.
 *
 * Until now a ceremony only had two ways to gain a nominee — an operator typed one, or a
 * fan left a free-text suggestion — so there was no record of who asked for what, on what
 * evidence, or why it was accepted. These tables make an entry a first-class object with
 * its own life: filed, checked, reviewed, decided, processed and recognised.
 *
 * The review state (`status`) and the work done after approval (`processing_status`) are
 * two columns on purpose. Approval is a human decision about an entry; processing is the
 * machine consequence of that decision. Folding them together is how an entry ends up on a
 * ballot that nobody approved, or an approved entry silently never reaches the ballot.
 *
 * `subject_lock` is the duplicate rule written into the database rather than into a
 * controller: one live-or-decided entry per subject per category, whoever filed it. It is
 * nulled when an entry is withdrawn so the subject may be entered again, and every engine
 * that wants to second an existing entry does that instead of inserting a rival row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('award_applications', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('award_edition_id')->constrained('award_editions')->cascadeOnDelete();
            $table->foreignId('award_category_id')->constrained('award_categories')->cascadeOnDelete();
            // Copied from the category when the entry is filed, so a later re-tagging of
            // the category cannot move somebody's entry into a different vertical's queue.
            $table->string('vertical', 40)->nullable();
            $table->string('entry_type', 12)->default('self');
            $table->foreignId('applicant_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('subject_signature', 160);
            $table->string('subject_lock', 191)->nullable()->unique();
            $table->string('name', 160);
            $table->string('name_myanmar', 160)->nullable();
            $table->string('work_title', 200)->nullable();
            $table->string('work_url', 500)->nullable();
            $table->string('representative_name', 160)->nullable();
            $table->string('city', 120)->nullable();
            $table->text('bio')->nullable();
            $table->json('payload')->nullable();
            // The rule set as it stood when the entry was filed. Rules are edited after a
            // season opens; a decision must stay explainable against what was published
            // at the time, not against whoever last touched the rule row.
            $table->json('eligibility_snapshot')->nullable();
            $table->string('eligibility_status', 12)->default('unchecked');
            $table->string('status', 24)->default('submitted');
            $table->unsignedTinyInteger('revision')->default(1);
            $table->foreignId('parent_id')->nullable()->constrained('award_applications')->nullOnDelete();
            $table->unsignedInteger('supports_count')->default(0);
            // Reviewer facts. A decision without an author and a moment is not auditable.
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decision_code', 40)->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('corrections_due_at')->nullable();
            // Processing is separate from approval, and its failure has to be visible.
            $table->string('processing_status', 16)->default('not_started');
            $table->timestamp('processed_at')->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('award_nominee_id')->nullable()->constrained('award_nominees')->nullOnDelete();
            $table->text('processing_note')->nullable();
            $table->string('result_status', 20)->nullable();
            $table->timestamp('result_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'reviewed_at'], 'award_applications_queue_index');
            $table->index(['award_edition_id', 'status'], 'award_applications_edition_index');
            $table->index(['vertical', 'status'], 'award_applications_vertical_index');
            $table->index(['applicant_user_id', 'status'], 'award_applications_member_index');
            $table->index(['processing_status', 'status'], 'award_applications_processing_index');
            $table->index(['award_category_id', 'subject_signature'], 'award_applications_subject_index');
        });

        Schema::create('award_application_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_application_id')->constrained('award_applications')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            // Which required-evidence slot the file answers, so a reviewer can see that
            // "proof_of_release" is missing without counting attachments.
            $table->string('field', 60)->nullable();
            $table->string('kind', 12)->default('document');
            $table->string('disk', 40)->nullable();
            $table->string('path', 500)->nullable();
            $table->string('url', 600)->nullable();
            $table->string('original_name', 200)->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedInteger('size_kb')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->string('caption', 300)->nullable();
            $table->string('scan_status', 12)->default('skipped');
            $table->timestamp('scanned_at')->nullable();
            $table->string('review_state', 12)->default('awaiting');
            $table->string('review_note', 300)->nullable();
            $table->timestamps();

            $table->index(['award_application_id', 'kind'], 'award_documents_kind_index');
            $table->index('checksum', 'award_documents_checksum_index');
        });

        Schema::create('award_application_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_application_id')->constrained('award_applications')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_kind', 12)->default('system');
            $table->string('type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('message')->nullable();
            $table->json('meta')->nullable();
            // Append-only: this is the evidence a member is owed when they ask why their
            // entry took eleven days, so nothing here is ever rewritten in place.
            $table->timestamp('created_at')->nullable();

            $table->index(['award_application_id', 'id'], 'award_application_events_order_index');
        });

        Schema::create('award_application_supports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_application_id')->constrained('award_applications')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 300)->nullable();
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();

            // One second per member per entry: the crowd's support has to mean something,
            // which it cannot if the same member can pile on unlimited backing.
            $table->unique(['award_application_id', 'user_id'], 'award_support_member_unique');
            $table->index('user_id', 'award_supports_user_index');
        });

        Schema::create('award_eligibility_rules', function (Blueprint $table) {
            $table->id();
            // global < vertical < edition < category. The narrowest scope that names a
            // rule wins, so every member in the same category is held to the same line.
            $table->string('scope', 12)->default('global');
            $table->string('vertical', 40)->nullable();
            $table->foreignId('award_edition_id')->nullable()->constrained('award_editions')->cascadeOnDelete();
            $table->foreignId('award_category_id')->nullable()->constrained('award_categories')->cascadeOnDelete();
            $table->string('rule_key', 60);
            $table->string('comparator', 12)->default('min');
            $table->json('value')->nullable();
            $table->string('message', 300)->nullable();
            $table->boolean('blocking')->default(true);
            $table->boolean('active')->default(true);
            $table->unsignedTinyInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['scope', 'active'], 'award_rules_scope_index');
            $table->index(['award_category_id', 'rule_key'], 'award_rules_category_index');
        });

        Schema::create('award_recognitions', function (Blueprint $table) {
            $table->id();
            $table->string('reference_number', 40)->unique();
            $table->string('verification_code', 40)->unique();
            $table->foreignId('award_application_id')->constrained('award_applications')->cascadeOnDelete();
            $table->foreignId('award_edition_id')->constrained('award_editions')->cascadeOnDelete();
            $table->foreignId('award_category_id')->constrained('award_categories')->cascadeOnDelete();
            $table->foreignId('award_nominee_id')->nullable()->constrained('award_nominees')->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('title', 200);
            $table->string('recipient_name', 160);
            $table->string('issuer_name', 160)->nullable();
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('currency', 8)->nullable();
            $table->string('status', 12)->default('issued');
            $table->timestamp('issued_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            // Re-running processing must never print a second certificate or pay a second
            // bonus, so an entry can hold only one recognition of each kind.
            $table->unique(['award_application_id', 'kind'], 'award_recognition_entry_unique');
            $table->index(['user_id', 'kind'], 'award_recognitions_member_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('award_recognitions');
        Schema::dropIfExists('award_eligibility_rules');
        Schema::dropIfExists('award_application_supports');
        Schema::dropIfExists('award_application_events');
        Schema::dropIfExists('award_application_documents');
        Schema::dropIfExists('award_applications');
    }
};
