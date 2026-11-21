<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_campaigns', function (Blueprint $table): void {
            $table->unsignedSmallInteger('duration_days')->default(7)->after('link_url');
            $table->timestamp('paused_at')->nullable()->after('ends_at');
            $table->timestamp('reviewed_at')->nullable()->after('paused_at');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')->constrained('users')->nullOnDelete();
            $table->string('review_note', 255)->nullable()->after('reviewed_by');

            $table->index(['status', 'ends_at']);
        });

        Schema::create('ad_daily_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('reach')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->unsignedBigInteger('spend')->default(0);
            $table->timestamps();

            $table->unique(['ad_campaign_id', 'day']);
            $table->index('day');
        });

        $this->backfillDailyMetrics();
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_daily_metrics');

        Schema::table('ad_campaigns', function (Blueprint $table): void {
            $table->dropForeign(['reviewed_by']);
            $table->dropIndex(['status', 'ends_at']);
            $table->dropColumn(['duration_days', 'paused_at', 'reviewed_at', 'reviewed_by', 'review_note']);
        });
    }

    private function backfillDailyMetrics(): void
    {
        if (! Schema::hasTable('ad_viewers')) {
            return;
        }

        DB::table('ad_daily_metrics')->insertUsing(
            ['ad_campaign_id', 'day', 'impressions', 'reach', 'clicks', 'spend', 'created_at', 'updated_at'],
            DB::table('ad_viewers')
                ->selectRaw('ad_campaign_id, DATE(first_seen_at) as day, COUNT(*) as impressions, COUNT(*) as reach, SUM(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END) as clicks, 0 as spend')
                ->selectRaw('MIN(first_seen_at) as created_at, MIN(first_seen_at) as updated_at')
                ->whereNotNull('first_seen_at')
                ->groupBy('ad_campaign_id', 'day'),
        );
    }
};
