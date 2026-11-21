<?php

namespace App\Modules\Donations\Http\Controllers;

use App\Modules\Donations\Http\Resources\DonationRecurringPlanResource;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Donations\Services\DonationRecurringService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DonationRecurringController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(DonationRecurringPlan::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $plans = $request->user()
            ->donationRecurringPlans()
            ->with('campaign')
            ->when(isset($validated['status']), fn (Builder $query) => $query
                ->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query
                ->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $plans
                ->map(fn (DonationRecurringPlan $plan) => (new DonationRecurringPlanResource($plan))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $plans->count() === $limit ? $plans->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, DonationRecurringService $plans): JsonResponse
    {
        $validated = $request->validate([
            'donation_campaign_id' => ['required', 'integer', 'exists:donation_campaigns,id'],
            'amount' => [
                'required',
                'integer',
                'min:'.max(1, (int) config('atutu.donations.recurring.min_amount', 500)),
                'max:'.max(1, (int) config('atutu.donations.recurring.max_amount', 5000000)),
            ],
            'frequency' => [
                'nullable',
                Rule::in((array) config('atutu.donations.recurring.frequencies', DonationRecurringPlan::FREQUENCIES)),
            ],
            'message' => ['nullable', 'string', 'max:300'],
            'anonymous' => ['nullable', 'boolean'],
        ]);

        $campaign = DonationCampaign::query()->findOrFail(
            (int) $validated['donation_campaign_id'],
        );

        $plan = $plans->create($request->user(), $campaign, [
            'amount' => (int) $validated['amount'],
            'frequency' => $validated['frequency'] ?? DonationRecurringPlan::FREQUENCY_MONTHLY,
            'message' => $validated['message'] ?? null,
            'anonymous' => (bool) ($validated['anonymous'] ?? false),
        ]);

        $plan->load('campaign');

        return response()->json([
            'recurring_donation' => (new DonationRecurringPlanResource($plan))->resolve($request),
        ], 201);
    }

    public function update(
        Request $request,
        DonationRecurringPlan $plan,
        DonationRecurringService $plans,
    ): JsonResponse {
        $this->authorizeOwner($request, $plan);

        $validated = $request->validate([
            'amount' => [
                'nullable',
                'integer',
                'min:'.max(1, (int) config('atutu.donations.recurring.min_amount', 500)),
                'max:'.max(1, (int) config('atutu.donations.recurring.max_amount', 5000000)),
            ],
            'message' => ['nullable', 'string', 'max:300'],
            'anonymous' => ['nullable', 'boolean'],
        ]);

        if (array_key_exists('amount', $validated) && $validated['amount'] === null) {
            unset($validated['amount']);
        }

        $plan = $plans->update($plan, $validated);

        $plan->load('campaign');

        return response()->json([
            'recurring_donation' => (new DonationRecurringPlanResource($plan))->resolve($request),
        ]);
    }

    public function pause(
        Request $request,
        DonationRecurringPlan $plan,
        DonationRecurringService $plans,
    ): JsonResponse {
        $this->authorizeOwner($request, $plan);
        $plan = $plans->pause($plan)->load('campaign');

        return response()->json([
            'recurring_donation' => (new DonationRecurringPlanResource($plan))->resolve($request),
        ]);
    }

    public function resume(
        Request $request,
        DonationRecurringPlan $plan,
        DonationRecurringService $plans,
    ): JsonResponse {
        $this->authorizeOwner($request, $plan);
        $plan = $plans->resume($plan)->load('campaign');

        return response()->json([
            'recurring_donation' => (new DonationRecurringPlanResource($plan))->resolve($request),
        ]);
    }

    public function cancel(
        Request $request,
        DonationRecurringPlan $plan,
        DonationRecurringService $plans,
    ): JsonResponse {
        $this->authorizeOwner($request, $plan);
        $plan = $plans->cancel($plan)->load('campaign');

        return response()->json([
            'recurring_donation' => (new DonationRecurringPlanResource($plan))->resolve($request),
        ]);
    }

    private function authorizeOwner(Request $request, DonationRecurringPlan $plan): void
    {
        abort_unless((int) $plan->user_id === (int) $request->user()->id, 404);
    }
}
