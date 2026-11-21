<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $sqlite = $driver === 'sqlite';

        // ---------------------------------------------------------------------
        // 1. Professional commission overrides and debt blocks.
        // ---------------------------------------------------------------------
        Schema::table('hire_profiles', function (Blueprint $table): void {
            $table->unsignedSmallInteger('commission_bps')->nullable();
            $table->timestamp('jobs_blocked_at')->nullable();
            $table->string('jobs_blocked_reason', 191)->nullable();
        });

        // ---------------------------------------------------------------------
        // 2. Chat offers.
        // ---------------------------------------------------------------------
        Schema::create('hire_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->constrained('hire_service_requests')->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('offered_by', 16);
            $table->unsignedBigInteger('professional_id')->nullable();
            $table->unsignedBigInteger('hire_profile_id')->nullable();
            $table->string('job_type', 24);
            $table->string('currency', 3)->default('MMK');
            $table->bigInteger('price');
            $table->bigInteger('total_amount');
            $table->unsignedSmallInteger('sessions_count')->default(1);
            $table->unsignedSmallInteger('session_duration_minutes')->nullable();
            $table->decimal('estimated_hours', 5, 2)->nullable();
            $table->decimal('max_hours', 5, 2)->nullable();
            $table->json('recurrence')->nullable();
            $table->timestamp('scheduled_start_at')->nullable();
            $table->timestamp('scheduled_end_at')->nullable();
            $table->string('settlement_plan', 16)->default('per_session');
            $table->unsignedSmallInteger('milestone_size')->nullable();
            $table->unsignedSmallInteger('cancellation_hours')->default(24);
            $table->text('terms')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('supersedes_offer_id')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedBigInteger('accepted_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 191)->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique('message_id');
            $table->index(['request_id', 'status', 'id'], 'idx_hire_offers_request');
            $table->index(['conversation_id', 'id'], 'idx_hire_offers_conversation');
            $table->index(['professional_id', 'status'], 'idx_hire_offers_professional');
            $table->index(['status', 'expires_at'], 'idx_hire_offers_expiry');
            $table->index('supersedes_offer_id');
        });

        if (! $sqlite) {
            Schema::table('hire_offers', function (Blueprint $table): void {
                $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
                $table->foreign('message_id')->references('id')->on('messages')->nullOnDelete();
                $table->foreign('created_by')->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('professional_id')->references('id')->on('users')->nullOnDelete();
                $table->foreign('hire_profile_id')->references('id')->on('hire_profiles')->nullOnDelete();
                $table->foreign('accepted_by')->references('id')->on('users')->nullOnDelete();
                $table->foreign('supersedes_offer_id')->references('id')->on('hire_offers')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------------
        // 3. Session work units generated when an offer is accepted.
        // ---------------------------------------------------------------------
        Schema::create('hire_job_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->constrained('hire_service_requests')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('hire_offers')->cascadeOnDelete();
            $table->unsignedBigInteger('professional_id');
            $table->unsignedSmallInteger('sequence');
            $table->string('status', 20)->default('scheduled');
            $table->timestamp('scheduled_start_at');
            $table->timestamp('scheduled_end_at')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('work_completed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancellation_reason', 191)->nullable();
            $table->decimal('hours_worked', 5, 2)->nullable();
            $table->bigInteger('amount')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->text('professional_notes')->nullable();
            $table->json('evidence')->nullable();
            $table->unsignedSmallInteger('rework_count')->default(0);
            $table->string('rework_reason', 500)->nullable();
            $table->timestamp('last_rework_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['request_id', 'sequence'], 'uq_hire_sessions_request_sequence');
            $table->index(['status', 'scheduled_start_at'], 'idx_hire_sessions_status_start');
            $table->index(['professional_id', 'status'], 'idx_hire_sessions_professional');
            $table->index(['request_id', 'status', 'sequence'], 'idx_hire_sessions_request_status');
            $table->index('offer_id');
        });

        if (! $sqlite) {
            Schema::table('hire_job_sessions', function (Blueprint $table): void {
                $table->foreign('professional_id')->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('cancelled_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------------
        // 4. Request lock/agreement fields.
        // ---------------------------------------------------------------------
        if (! $sqlite) {
            Schema::table('hire_service_requests', function (Blueprint $table): void {
                $table->string('status', 24)->default('open')->change();
                $table->string('payment_status', 20)->default('unpaid')->change();
                $table->string('cancelled_by', 16)->nullable()->change();
            });
        }

        Schema::table('hire_service_requests', function (Blueprint $table): void {
            $table->string('job_type', 24)->nullable();
            $table->bigInteger('posting_fee')->default(0);
            $table->unsignedBigInteger('posting_fee_payment_id')->nullable();
            $table->timestamp('posting_fee_refunded_at')->nullable();
            $table->string('payment_timing', 12)->default('postpaid');
            $table->unsignedBigInteger('accepted_offer_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('active_session_id')->nullable();
            $table->timestamp('agreed_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->unsignedSmallInteger('sessions_total')->default(0);
            $table->unsignedSmallInteger('sessions_settled')->default(0);
            $table->boolean('rating_due')->default(false);
            $table->timestamp('expires_at')->nullable();
            $table->json('agreed_terms')->nullable();
            $table->timestamp('last_activity_at')->nullable();

            $table->unique('accepted_offer_id');
            $table->index(['status', 'expires_at'], 'idx_hire_requests_expiry');
        });

        if (! $sqlite) {
            Schema::table('hire_service_requests', function (Blueprint $table): void {
                $table->foreign('posting_fee_payment_id')->references('id')->on('payments')->nullOnDelete();
                $table->foreign('accepted_offer_id')->references('id')->on('hire_offers')->nullOnDelete();
                $table->foreign('conversation_id')->references('id')->on('conversations')->nullOnDelete();
                $table->foreign('active_session_id')->references('id')->on('hire_job_sessions')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------------
        // 5. Applications own a conversation so negotiation can start now.
        // ---------------------------------------------------------------------
        Schema::table('hire_bids', function (Blueprint $table): void {
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->string('source', 20)->default('request_feed');
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('rejected_reason', 191)->nullable();
            $table->index('conversation_id');
        });

        if (! $sqlite) {
            Schema::table('hire_bids', function (Blueprint $table): void {
                $table->foreign('conversation_id')->references('id')->on('conversations')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------------
        // 6. One invoice per session/milestone instead of one per request.
        // ---------------------------------------------------------------------
        if (! $sqlite) {
            Schema::table('hire_invoices', function (Blueprint $table): void {
                $table->string('status', 20)->default('issued')->change();
            });
        }

        Schema::table('hire_invoices', function (Blueprint $table): void {
            $table->unsignedSmallInteger('sequence')->default(1);
            $table->string('job_type', 24)->nullable();
            $table->string('settlement_plan', 16)->default('per_session');
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->unsignedSmallInteger('commission_bps')->default(1000);
            $table->string('commission_status', 16)->default('pending');
            $table->timestamp('commission_collected_at')->nullable();
            $table->string('payment_channel', 16)->nullable();
            $table->timestamp('customer_sent_at')->nullable();
            $table->timestamp('professional_received_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('disputed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 191)->nullable();

            $table->unique(['service_request_id', 'sequence'], 'uq_hire_invoices_request_sequence');
            $table->index(['status', 'due_at'], 'idx_hire_invoices_status_due');
            $table->index(['professional_id', 'status'], 'idx_hire_invoices_professional_status');
        });

        Schema::table('hire_invoices', function (Blueprint $table): void {
            $table->dropUnique('hire_invoices_service_request_id_unique');
        });

        Schema::create('hire_invoice_sessions', function (Blueprint $table): void {
            $table->foreignId('invoice_id')->constrained('hire_invoices')->cascadeOnDelete();
            $table->foreignId('session_id')->constrained('hire_job_sessions')->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->timestamp('created_at')->nullable();

            $table->primary(['invoice_id', 'session_id']);
            $table->unique('session_id');
        });

        // ---------------------------------------------------------------------
        // 7. Reviews become per settled invoice.
        // ---------------------------------------------------------------------
        Schema::table('hire_reviews', function (Blueprint $table): void {
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('session_id')->nullable();
            $table->string('reviewer_role', 16)->default('customer');
            $table->json('tags')->nullable();
            $table->json('dimensions')->nullable();
            $table->boolean('is_public')->default(true);
            $table->text('professional_reply')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->unsignedBigInteger('hidden_by')->nullable();

            $table->unique('invoice_id');
            $table->index('service_request_id');
            $table->index(['professional_id', 'rating', 'created_at'], 'idx_hire_reviews_professional_rating');
            $table->index(['professional_id', 'created_at'], 'idx_hire_reviews_tags');
        });

        if (! $sqlite) {
            Schema::table('hire_reviews', function (Blueprint $table): void {
                $table->foreign('invoice_id')->references('id')->on('hire_invoices')->nullOnDelete();
                $table->foreign('session_id')->references('id')->on('hire_job_sessions')->nullOnDelete();
                $table->foreign('hidden_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        Schema::table('hire_reviews', function (Blueprint $table): void {
            $table->dropUnique('hire_reviews_service_request_id_unique');
        });

        // ---------------------------------------------------------------------
        // 8. Declared payment confirmation timestamps.
        // ---------------------------------------------------------------------
        Schema::table('payments', function (Blueprint $table): void {
            $table->timestamp('reported_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->string('channel_reference', 191)->nullable();

            $table->dropIndex('payments_subject_type_subject_id_index');
            $table->index(['subject_type', 'subject_id', 'status'], 'idx_payments_subject_status');
        });

        if (! $sqlite) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->foreign('confirmed_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------------
        // 9. Event audit columns.
        // ---------------------------------------------------------------------
        Schema::table('hire_request_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('session_id')->nullable();
            $table->char('correlation_id', 26)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->index(['session_id', 'id'], 'idx_hire_events_session');
        });

        if (! $sqlite) {
            Schema::table('hire_request_events', function (Blueprint $table): void {
                $table->foreign('session_id')->references('id')->on('hire_job_sessions')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------------
        // 10. One accepted offer per request. MariaDB needs a generated column;
        //     SQLite supports a partial unique index.
        // ---------------------------------------------------------------------
        if ($sqlite) {
            DB::statement(
                "CREATE UNIQUE INDEX uq_hire_offers_one_accepted ON hire_offers (request_id) WHERE status = 'accepted'",
            );
        } else {
            DB::statement(
                "ALTER TABLE hire_offers ADD COLUMN accepted_request_id BIGINT UNSIGNED "
                ."GENERATED ALWAYS AS (CASE WHEN status = 'accepted' THEN request_id END) STORED",
            );
            DB::statement(
                'ALTER TABLE hire_offers ADD UNIQUE KEY uq_hire_offers_one_accepted (accepted_request_id)',
            );
        }

        // ---------------------------------------------------------------------
        // 11. Backfill legacy escrow-era rows.
        // ---------------------------------------------------------------------
        DB::table('hire_service_requests')
            ->whereNull('job_type')
            ->update(['job_type' => 'one_off']);

        DB::table('hire_service_requests')
            ->where('sessions_total', 0)
            ->whereIn('status', ['assigned', 'en_route', 'arrived', 'in_progress', 'completed'])
            ->update(['sessions_total' => 1]);

        DB::table('hire_service_requests')
            ->where('payment_status', 'held')
            ->update(['payment_timing' => 'escrow']);

        DB::table('hire_invoices')
            ->where(function ($query): void {
                $query->where('sequence', 0)->orWhereNull('sequence');
            })
            ->update(['sequence' => 1]);
    }

    public function down(): void
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        if ($sqlite) {
            DB::statement('DROP INDEX IF EXISTS uq_hire_offers_one_accepted');
        } else {
            DB::statement('ALTER TABLE hire_offers DROP INDEX uq_hire_offers_one_accepted');
            DB::statement('ALTER TABLE hire_offers DROP COLUMN accepted_request_id');
        }

        Schema::dropIfExists('hire_invoice_sessions');

        if (! $sqlite) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->dropForeign(['confirmed_by']);
            });

            Schema::table('hire_request_events', function (Blueprint $table): void {
                $table->dropForeign(['session_id']);
            });

            Schema::table('hire_reviews', function (Blueprint $table): void {
                $table->dropForeign(['invoice_id']);
                $table->dropForeign(['session_id']);
                $table->dropForeign(['hidden_by']);
            });

            Schema::table('hire_service_requests', function (Blueprint $table): void {
                $table->dropForeign(['posting_fee_payment_id']);
                $table->dropForeign(['accepted_offer_id']);
                $table->dropForeign(['conversation_id']);
                $table->dropForeign(['active_session_id']);
            });

            Schema::table('hire_bids', function (Blueprint $table): void {
                $table->dropForeign(['conversation_id']);
            });

            Schema::table('hire_job_sessions', function (Blueprint $table): void {
                $table->dropForeign(['professional_id']);
                $table->dropForeign(['cancelled_by']);
            });

            Schema::table('hire_offers', function (Blueprint $table): void {
                $table->dropForeign(['conversation_id']);
                $table->dropForeign(['message_id']);
                $table->dropForeign(['created_by']);
                $table->dropForeign(['professional_id']);
                $table->dropForeign(['hire_profile_id']);
                $table->dropForeign(['accepted_by']);
                $table->dropForeign(['supersedes_offer_id']);
            });
        }

        Schema::table('hire_reviews', function (Blueprint $table): void {
            $table->dropUnique('hire_reviews_invoice_id_unique');
            $table->dropIndex('idx_hire_reviews_professional_rating');
            $table->dropIndex('idx_hire_reviews_tags');
            $table->unique('service_request_id');
            $table->dropIndex(['service_request_id']);
            $table->dropColumn([
                'invoice_id', 'session_id', 'reviewer_role', 'tags', 'dimensions',
                'is_public', 'professional_reply', 'replied_at', 'hidden_at', 'hidden_by',
            ]);
        });

        Schema::table('hire_invoices', function (Blueprint $table): void {
            $table->unique('service_request_id');
            $table->dropUnique('uq_hire_invoices_request_sequence');
            $table->dropIndex('idx_hire_invoices_status_due');
            $table->dropIndex('idx_hire_invoices_professional_status');
            $table->dropColumn([
                'sequence', 'job_type', 'settlement_plan', 'period_start', 'period_end',
                'commission_bps', 'commission_status', 'commission_collected_at',
                'payment_channel', 'customer_sent_at', 'professional_received_at',
                'due_at', 'disputed_at', 'voided_at', 'void_reason',
            ]);
        });

        Schema::table('hire_bids', function (Blueprint $table): void {
            $table->dropIndex(['conversation_id']);
            $table->dropColumn(['conversation_id', 'source', 'withdrawn_at', 'rejected_reason']);
        });

        Schema::table('hire_service_requests', function (Blueprint $table): void {
            $table->dropUnique(['accepted_offer_id']);
            $table->dropIndex('idx_hire_requests_expiry');
            $table->dropColumn([
                'job_type', 'posting_fee', 'posting_fee_payment_id', 'posting_fee_refunded_at',
                'payment_timing', 'accepted_offer_id', 'conversation_id', 'active_session_id',
                'agreed_at', 'locked_at', 'sessions_total', 'sessions_settled', 'rating_due',
                'expires_at', 'agreed_terms', 'last_activity_at',
            ]);
        });

        Schema::dropIfExists('hire_job_sessions');
        Schema::dropIfExists('hire_offers');

        Schema::table('hire_profiles', function (Blueprint $table): void {
            $table->dropColumn(['commission_bps', 'jobs_blocked_at', 'jobs_blocked_reason']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('idx_payments_subject_status');
            $table->index(['subject_type', 'subject_id'], 'payments_subject_type_subject_id_index');
            $table->dropColumn(['reported_at', 'confirmed_at', 'confirmed_by', 'channel_reference']);
        });

        Schema::table('hire_request_events', function (Blueprint $table): void {
            $table->dropIndex('idx_hire_events_session');
            $table->dropColumn(['session_id', 'correlation_id', 'ip_address']);
        });
    }
};
