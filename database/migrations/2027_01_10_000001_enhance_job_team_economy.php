<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team economy v2.
 *
 * Turns an invite-only crew into a public work crew: a profile other members
 * and employers can discover, a crew that can apply to a job or bid on a
 * HireMe! request as one unit, and a crew whose settlement is split into the
 * members' wallets through the existing double-entry ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addTeamProfileColumns();
        $this->addMemberColumns();
        $this->createEngagementsTable();
        $this->createEarningsTable();
        $this->createReviewsTable();
        $this->attachTeamToWorkflowTables();
    }

    private function addTeamProfileColumns(): void
    {
        if (! Schema::hasTable('job_teams')) {
            return;
        }

        $columns = [
            'slug' => fn (Blueprint $table) => $table->string('slug', 140)->nullable()->unique()->after('uuid'),
            'headline' => fn (Blueprint $table) => $table->string('headline', 160)->nullable()->after('profession'),
            'about' => fn (Blueprint $table) => $table->text('about')->nullable()->after('description'),
            'skills' => fn (Blueprint $table) => $table->json('skills')->nullable()->after('about'),
            'languages' => fn (Blueprint $table) => $table->json('languages')->nullable()->after('skills'),
            'service_area' => fn (Blueprint $table) => $table->string('service_area', 160)->nullable()->after('languages'),
            'city' => fn (Blueprint $table) => $table->string('city', 80)->nullable()->after('service_area'),
            'country_code' => fn (Blueprint $table) => $table->char('country_code', 2)->nullable()->after('city'),
            'latitude' => fn (Blueprint $table) => $table->decimal('latitude', 10, 7)->nullable()->after('country_code'),
            'longitude' => fn (Blueprint $table) => $table->decimal('longitude', 10, 7)->nullable()->after('latitude'),
            'availability' => fn (Blueprint $table) => $table->json('availability')->nullable()->after('longitude'),
            'min_rate' => fn (Blueprint $table) => $table->unsignedBigInteger('min_rate')->nullable()->after('availability'),
            'max_rate' => fn (Blueprint $table) => $table->unsignedBigInteger('max_rate')->nullable()->after('min_rate'),
            'currency' => fn (Blueprint $table) => $table->char('currency', 3)->default('ATT')->after('max_rate'),
            'avatar_url' => fn (Blueprint $table) => $table->string('avatar_url', 255)->nullable()->after('currency'),
            'cover_url' => fn (Blueprint $table) => $table->string('cover_url', 255)->nullable()->after('avatar_url'),
            'visibility' => fn (Blueprint $table) => $table->string('visibility', 20)->default('public')->after('is_active'),
            'is_verified' => fn (Blueprint $table) => $table->boolean('is_verified')->default(false)->after('visibility'),
            'verified_at' => fn (Blueprint $table) => $table->timestamp('verified_at')->nullable()->after('is_verified'),
            'verified_by' => fn (Blueprint $table) => $table->foreignId('verified_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete(),
            'suspended_at' => fn (Blueprint $table) => $table->timestamp('suspended_at')->nullable()->after('verified_by'),
            'suspension_reason' => fn (Blueprint $table) => $table->string('suspension_reason', 255)->nullable()->after('suspended_at'),
            'rating_avg' => fn (Blueprint $table) => $table->decimal('rating_avg', 3, 2)->default(0)->after('suspension_reason'),
            'reviews_count' => fn (Blueprint $table) => $table->unsignedInteger('reviews_count')->default(0)->after('rating_avg'),
            'completed_engagements' => fn (Blueprint $table) => $table->unsignedInteger('completed_engagements')->default(0)->after('reviews_count'),
            'total_earnings' => fn (Blueprint $table) => $table->unsignedBigInteger('total_earnings')->default(0)->after('completed_engagements'),
        ];

        foreach ($columns as $name => $definition) {
            if (Schema::hasColumn('job_teams', $name)) {
                continue;
            }

            Schema::table('job_teams', function (Blueprint $table) use ($definition): void {
                $definition($table);
            });
        }
    }

    private function addMemberColumns(): void
    {
        if (! Schema::hasTable('job_team_members')) {
            return;
        }

        $columns = [
            'title' => fn (Blueprint $table) => $table->string('title', 80)->nullable()->after('role'),
            'skills' => fn (Blueprint $table) => $table->json('skills')->nullable()->after('title'),
            'availability' => fn (Blueprint $table) => $table->json('availability')->nullable()->after('skills'),
            'hourly_rate' => fn (Blueprint $table) => $table->unsignedBigInteger('hourly_rate')->nullable()->after('availability'),
            'payout_bps' => fn (Blueprint $table) => $table->unsignedSmallInteger('payout_bps')->default(0)->after('hourly_rate'),
            'is_public' => fn (Blueprint $table) => $table->boolean('is_public')->default(true)->after('payout_bps'),
            'completed_count' => fn (Blueprint $table) => $table->unsignedInteger('completed_count')->default(0)->after('is_public'),
        ];

        foreach ($columns as $name => $definition) {
            if (Schema::hasColumn('job_team_members', $name)) {
                continue;
            }

            Schema::table('job_team_members', function (Blueprint $table) use ($definition): void {
                $definition($table);
            });
        }
    }

    private function createEngagementsTable(): void
    {
        if (Schema::hasTable('job_team_engagements')) {
            return;
        }

        Schema::create('job_team_engagements', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 26)->unique();
            $table->foreignId('team_id')->constrained('job_teams')->cascadeOnDelete();
            $table->foreignId('job_posting_id')->nullable()->constrained('job_postings')->cascadeOnDelete();
            $table->foreignId('hire_request_id')->nullable()->constrained('hire_service_requests')->cascadeOnDelete();
            $table->foreignId('hire_bid_id')->nullable()->constrained('hire_bids')->nullOnDelete();
            $table->foreignId('lead_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 12);
            $table->string('status', 20)->default('applied');
            $table->text('message')->nullable();
            $table->unsignedBigInteger('proposed_amount')->nullable();
            $table->unsignedBigInteger('agreed_amount')->nullable();
            $table->char('currency', 3)->default('MMK');
            $table->json('payout_plan')->nullable();
            $table->unsignedBigInteger('gross')->nullable();
            $table->unsignedBigInteger('platform_fee')->nullable();
            $table->unsignedBigInteger('net')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status']);
            $table->index(['job_posting_id', 'status']);
            $table->index(['hire_request_id', 'status']);
            $table->index(['lead_user_id', 'status']);
        });
    }

    private function createEarningsTable(): void
    {
        if (Schema::hasTable('job_team_earnings')) {
            return;
        }

        Schema::create('job_team_earnings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('job_teams')->cascadeOnDelete();
            $table->foreignId('engagement_id')->nullable()->constrained('job_team_engagements')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('hire_invoices')->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('member');
            $table->unsignedSmallInteger('bps')->default(0);
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3)->default('MMK');
            $table->string('status', 20)->default('paid');
            $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['invoice_id', 'user_id']);
            $table->index(['team_id', 'status']);
            $table->index(['user_id', 'status']);
        });
    }

    private function createReviewsTable(): void
    {
        if (Schema::hasTable('job_team_reviews')) {
            return;
        }

        Schema::create('job_team_reviews', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 26)->unique();
            $table->foreignId('team_id')->constrained('job_teams')->cascadeOnDelete();
            $table->foreignId('engagement_id')->nullable()->constrained('job_team_engagements')->nullOnDelete();
            $table->foreignId('job_posting_id')->nullable()->constrained('job_postings')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('hire_invoices')->nullOnDelete();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->unsignedTinyInteger('work_quality')->nullable();
            $table->unsignedTinyInteger('timeliness')->nullable();
            $table->unsignedTinyInteger('communication')->nullable();
            $table->text('comment')->nullable();
            $table->string('status', 20)->default('published');
            $table->timestamps();

            $table->unique(['engagement_id', 'author_id']);
            $table->index(['team_id', 'status']);
            $table->index(['author_id', 'created_at']);
        });
    }

    private function attachTeamToWorkflowTables(): void
    {
        if (Schema::hasTable('job_applications') && ! Schema::hasColumn('job_applications', 'team_id')) {
            Schema::table('job_applications', function (Blueprint $table): void {
                $table->foreignId('team_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('job_teams')
                    ->nullOnDelete();
                $table->index(['team_id', 'status']);
            });
        }

        if (Schema::hasTable('hire_bids') && ! Schema::hasColumn('hire_bids', 'team_id')) {
            Schema::table('hire_bids', function (Blueprint $table): void {
                $table->foreignId('team_id')
                    ->nullable()
                    ->after('professional_id')
                    ->constrained('job_teams')
                    ->nullOnDelete();
                $table->index(['team_id', 'status']);
            });
        }

        if (Schema::hasTable('hire_service_requests') && ! Schema::hasColumn('hire_service_requests', 'team_id')) {
            Schema::table('hire_service_requests', function (Blueprint $table): void {
                $table->foreignId('team_id')
                    ->nullable()
                    ->after('professional_id')
                    ->constrained('job_teams')
                    ->nullOnDelete();
                $table->index(['team_id', 'status']);
            });
        }

        if (Schema::hasTable('hire_invoices') && ! Schema::hasColumn('hire_invoices', 'team_id')) {
            Schema::table('hire_invoices', function (Blueprint $table): void {
                $table->foreignId('team_id')
                    ->nullable()
                    ->after('professional_id')
                    ->constrained('job_teams')
                    ->nullOnDelete();
                $table->index(['team_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        foreach ([
            ['hire_invoices', 'team_id'],
            ['hire_service_requests', 'team_id'],
            ['hire_bids', 'team_id'],
            ['job_applications', 'team_id'],
        ] as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $table) use ($column): void {
                    $table->dropConstrainedForeignId($column);
                });
            }
        }

        Schema::dropIfExists('job_team_reviews');
        Schema::dropIfExists('job_team_earnings');
        Schema::dropIfExists('job_team_engagements');

        foreach ([
            'total_earnings', 'completed_engagements', 'reviews_count', 'rating_avg',
            'suspension_reason', 'suspended_at', 'verified_by', 'verified_at',
            'is_verified', 'visibility', 'cover_url', 'avatar_url', 'currency',
            'max_rate', 'min_rate', 'availability', 'longitude', 'latitude',
            'country_code', 'city', 'service_area', 'languages', 'skills', 'about',
            'headline', 'slug',
        ] as $column) {
            if (Schema::hasColumn('job_teams', $column)) {
                Schema::table('job_teams', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }

        foreach ([
            'completed_count', 'is_public', 'payout_bps', 'hourly_rate',
            'availability', 'skills', 'title',
        ] as $column) {
            if (Schema::hasColumn('job_team_members', $column)) {
                Schema::table('job_team_members', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
