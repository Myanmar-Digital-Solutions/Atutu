<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a month is supposed to be worth, to the workspace or to one seat.
 *
 * A pipeline without a target is a list of hopes: nothing says whether this
 * month is going well. A target is one number per period, and the period is
 * stored as the first day of a month rather than a month number so the same row
 * shape serves a workspace that forecasts by quarter later without a migration.
 *
 * `member_id` is nullable — no seat means the whole workspace's target — and the
 * pair is matched in the service rather than by a unique index, because MySQL
 * treats the null in a unique key as distinct and would happily file the same
 * company-wide target for the same month twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_deals') || Schema::hasTable('crm_forecast_targets')) {
            return;
        }

        Schema::create('crm_forecast_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('suite_members')->cascadeOnDelete();
            $table->date('period');
            $table->bigInteger('amount')->default(0);
            $table->string('currency', 3)->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'member_id', 'period'], 'crm_forecast_targets_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_forecast_targets');
    }
};
