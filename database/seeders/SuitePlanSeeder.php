<?php

namespace Database\Seeders;

use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuitePlanFeature;
use Illuminate\Database\Seeder;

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
                'description' => 'Books, POS, CRM, Desk and Support, up to 25 seats.',
                'price' => 45000,
                'currency' => 'MMK',
                'billing_period' => SuitePlan::PERIOD_MONTHLY,
                'seat_limit' => 25,
                'is_public' => true,
                'position' => 20,
                'is_active' => true,
            ],
        );

        $apps = ['accounting', 'crm', 'desk', 'help-center'];

        foreach ($apps as $app) {
            SuitePlanFeature::query()->updateOrCreate(
                ['plan_id' => $starter->id, 'app' => $app, 'key' => 'included'],
                ['value' => 'true', 'value_numeric' => 1],
            );

            SuitePlanFeature::query()->updateOrCreate(
                ['plan_id' => $business->id, 'app' => $app, 'key' => 'included'],
                ['value' => 'true', 'value_numeric' => 1],
            );
        }

        SuitePlanFeature::query()->updateOrCreate(
            ['plan_id' => $business->id, 'app' => 'accounting', 'key' => 'documents_monthly_limit'],
            ['value' => '500', 'value_numeric' => 500],
        );
    }
}
