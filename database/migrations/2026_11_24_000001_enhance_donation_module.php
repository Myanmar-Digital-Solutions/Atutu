<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donation_campaigns', function (Blueprint $table): void {
            $table->timestamp('paused_at')->nullable()->after('ends_at');
            $table->timestamp('closed_at')->nullable()->after('paused_at');
            $table->timestamp('halfway_notified_at')->nullable()->after('closed_at');
            $table->timestamp('goal_reached_at')->nullable()->after('halfway_notified_at');
            $table->foreignId('created_by')->nullable()->after('goal_reached_at')
                ->constrained('users')->nullOnDelete();

            $table->index(['is_active', 'paused_at']);
        });

        Schema::table('donations', function (Blueprint $table): void {
            $table->string('reference', 40)->nullable()->after('id');
            $table->string('currency', 3)->default('MMK')->after('amount');
            $table->timestamp('refunded_at')->nullable()->after('status');
            $table->foreignId('refunded_by')->nullable()->after('refunded_at')
                ->constrained('users')->nullOnDelete();
            $table->string('refund_reason', 255)->nullable()->after('refunded_by');

            $table->unique('reference');
            $table->index(['status', 'created_at']);
            $table->index(['donation_campaign_id', 'status']);
        });

        Schema::create('donation_recurring_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('donation_campaign_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('MMK');
            $table->string('frequency', 20)->default('monthly');
            $table->string('status', 20)->default('active');
            $table->boolean('anonymous')->default(false);
            $table->string('message', 300)->nullable();
            $table->timestamp('next_run_at');
            $table->timestamp('last_run_at')->nullable();
            $table->foreignId('last_donation_id')->nullable()
                ->constrained('donations')->nullOnDelete();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_run_at']);
            $table->index(['user_id', 'status']);
            $table->index(['donation_campaign_id', 'status']);
        });

        Schema::table('donations', function (Blueprint $table): void {
            $table->foreignId('recurring_plan_id')->nullable()->after('user_id')
                ->constrained('donation_recurring_plans')->nullOnDelete();
        });

        Schema::create('donation_campaign_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('donation_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->string('image_url', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['donation_campaign_id', 'published_at'], 'donation_campaign_updates_campaign_published_index');
        });

        $this->backfillReferences();
        $this->backfillGoalReached();
    }

    public function down(): void
    {
        Schema::dropIfExists('donation_campaign_updates');

        Schema::table('donations', function (Blueprint $table): void {
            $table->dropForeign(['recurring_plan_id']);
            $table->dropColumn('recurring_plan_id');
        });

        Schema::dropIfExists('donation_recurring_plans');

        Schema::table('donations', function (Blueprint $table): void {
            $table->dropUnique(['reference']);
            $table->dropForeign(['refunded_by']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropIndex(['donation_campaign_id', 'status']);
            $table->dropColumn(['reference', 'currency', 'refunded_at', 'refunded_by', 'refund_reason']);
        });

        Schema::table('donation_campaigns', function (Blueprint $table): void {
            $table->dropForeign(['created_by']);
            $table->dropIndex(['is_active', 'paused_at']);
            $table->dropColumn([
                'paused_at',
                'closed_at',
                'halfway_notified_at',
                'goal_reached_at',
                'created_by',
            ]);
        });
    }

    private function backfillReferences(): void
    {
        DB::table('donations')
            ->whereNull('reference')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $created = $row->created_at ? Carbon::parse($row->created_at) : now();
                    $currency = DB::table('donation_campaigns')
                        ->where('id', $row->donation_campaign_id)
                        ->value('currency');

                    DB::table('donations')->where('id', $row->id)->update([
                        'reference' => 'DON-'.$created->format('Ymd').'-'.strtoupper(substr((string) Str::ulid(), -8)),
                        'currency' => $currency ?: 'ATT',
                    ]);
                }
            });
    }

    private function backfillGoalReached(): void
    {
        $campaigns = DB::table('donation_campaigns')->where('goal_amount', '>', 0)->get();

        foreach ($campaigns as $campaign) {
            $raised = (int) DB::table('donations')
                ->where('donation_campaign_id', $campaign->id)
                ->where('status', 'completed')
                ->sum('amount');

            if ($raised >= (int) $campaign->goal_amount) {
                $stamp = $campaign->updated_at ?? now();

                DB::table('donation_campaigns')->where('id', $campaign->id)->update([
                    'goal_reached_at' => $stamp,
                    'halfway_notified_at' => $stamp,
                ]);
            }
        }
    }
};
