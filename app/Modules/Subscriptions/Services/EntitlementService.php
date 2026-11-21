<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Subscriptions\Models\UsageRecord;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * What a workspace's current subscription lets it do, and how much it has used.
 *
 * Plan features are read from the active subscription's plan; add-on apps from the
 * subscription items. Meters (`usage_records`) are upserted per period with a row
 * lock, so two concurrent requests counting the same meter both stick.
 */
class EntitlementService
{
    public function currentSubscription(SuiteWorkspace $workspace): ?SuiteSubscription
    {
        return SuiteSubscription::query()
            ->with(['plan.features', 'items'])
            ->where('workspace_id', $workspace->id)
            ->active()
            ->latest('id')
            ->first();
    }

    /**
     * A numeric plan feature for one app: seats, monthly limits, document caps.
     * Null means the plan does not constrain it.
     */
    public function feature(SuiteWorkspace $workspace, string $app, string $key): ?int
    {
        $subscription = $this->currentSubscription($workspace);

        return $subscription?->plan?->featureValue($app, $key);
    }

    public function includesApp(SuiteWorkspace $workspace, string $app): bool
    {
        $subscription = $this->currentSubscription($workspace);

        if ($subscription === null) {
            return false;
        }

        return $subscription->covers($app);
    }

    /**
     * Increment a meter and report the new value. The unique index on
     * (workspace, app, key, period_start) plus a locked first-or-create keeps the
     * upsert race-free.
     */
    public function consume(SuiteWorkspace $workspace, string $app, string $key, int $quantity = 1): UsageRecord
    {
        [$start, $end] = $this->currentPeriod();

        return DB::transaction(function () use ($workspace, $app, $key, $quantity, $start, $end): UsageRecord {
            $record = UsageRecord::query()
                ->where('workspace_id', $workspace->id)
                ->where('app', $app)
                ->where('key', $key)
                ->where('period_start', $start->toDateString())
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                $record = new UsageRecord([
                    'app' => $app,
                    'key' => $key,
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'quantity' => 0,
                ]);
                $record->workspace_id = $workspace->id;
                $record->save();
            }

            $record->quantity = (int) $record->quantity + max(1, $quantity);
            $record->save();

            return $record;
        });
    }

    public function usage(SuiteWorkspace $workspace, string $app, string $key): int
    {
        [$start] = $this->currentPeriod();

        return (int) UsageRecord::query()
            ->where('workspace_id', $workspace->id)
            ->where('app', $app)
            ->where('key', $key)
            ->where('period_start', $start->toDateString())
            ->value('quantity');
    }

    /**
     * True when the workspace may consume one more unit of a limited meter.
     * An unconstrained feature (no plan limit, no subscription) always allows.
     */
    public function withinLimit(SuiteWorkspace $workspace, string $app, string $key): bool
    {
        $limit = $this->feature($workspace, $app, $key);

        if ($limit === null || $limit <= 0) {
            return true;
        }

        return $this->usage($workspace, $app, $key) < $limit;
    }

    /**
     * @return array{0: \Carbon\CarbonInterface, 1: \Carbon\CarbonInterface}
     */
    private function currentPeriod(): array
    {
        $start = now()->startOfMonth();
        $end = now()->endOfMonth();

        return [$start, $end];
    }
}
