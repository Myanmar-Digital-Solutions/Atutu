<?php

namespace Database\Seeders;

use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuitePlanFeature;
use App\Modules\Suite\Support\SuiteApps;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The two plans the Business Suite sells.
 *
 * Starter is the shop's own ledger and pipeline; Business is every app the suite
 * has routes for. The `included` feature is what a subscription is read against, so
 * the list below is the commercial promise the launcher renders: an app missing here
 * stays locked no matter what the workspace switched on.
 */
class SuitePlanSeeder extends Seeder
{
    public function run(): void
    {
        $starter = SuitePlan::query()->updateOrCreate(
            ['slug' => 'suite-starter'],
            [
                'name' => 'Business Suite Starter',
                'description' => 'Books and CRM for a single shop, up to 5 seats.',
                'price' => 15000,
                'currency' => 'MMK',
                'billing_period' => SuitePlan::PERIOD_MONTHLY,
                'seat_limit' => 5,
                'is_public' => true,
                'position' => 10,
                'is_active' => true,
            ],
        );

        $business = SuitePlan::query()->updateOrCreate(
            ['slug' => 'suite-business'],
            [
                'name' => 'Business Suite',
                'description' => 'Every suite app — Books, Gold POS, CRM, Desk, Support and People — up to 25 seats.',
                'price' => 45000,
                'currency' => 'MMK',
                'billing_period' => SuitePlan::PERIOD_MONTHLY,
                'seat_limit' => 25,
                'is_public' => true,
                'position' => 20,
                'is_active' => true,
            ],
        );

        $sold = [
            $starter->id => [SuiteApps::BOOKS, SuiteApps::CRM],
            $business->id => SuiteApps::slugs(),
        ];

        foreach ($sold as $planId => $apps) {
            // Re-seeding has to correct an old catalogue too: a feature row left
            // from a previous run would keep selling an app this plan no longer does.
            DB::table('suite_plan_features')
                ->where('plan_id', $planId)
                ->where('key', 'included')
                ->whereNotIn('app', $apps)
                ->delete();

            foreach ($apps as $app) {
                SuitePlanFeature::query()->updateOrCreate(
                    ['plan_id' => $planId, 'app' => $app, 'key' => 'included'],
                    ['value' => 'true', 'value_numeric' => 1],
                );
            }
        }

        SuitePlanFeature::query()->updateOrCreate(
            ['plan_id' => $starter->id, 'app' => SuiteApps::BOOKS, 'key' => 'documents_monthly_limit'],
            ['value' => '100', 'value_numeric' => 100],
        );

        SuitePlanFeature::query()->updateOrCreate(
            ['plan_id' => $business->id, 'app' => SuiteApps::BOOKS, 'key' => 'documents_monthly_limit'],
            ['value' => '500', 'value_numeric' => 500],
        );
    }
}
