<?php

namespace App\Modules\Donations\Http\Controllers;

use App\Modules\Donations\Http\Resources\DonationCampaignResource;
use App\Modules\Donations\Http\Resources\DonationResource;
use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Services\DonationService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DonationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(Donation::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $donations = $request->user()
            ->donations()
            ->with('campaign')
            ->when(isset($validated['status']), fn (Builder $query) => $query
                ->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query
                ->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $donations
                ->map(fn (Donation $donation) => (new DonationResource($donation))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $donations->count() === $limit ? $donations->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, Donation $donation): JsonResponse
    {
        if ((int) $donation->user_id !== (int) $request->user()->id) {
            abort(404);
        }

        $donation->load(['campaign', 'refundedBy']);

        return response()->json(
            (new DonationResource($donation))->resolve($request),
        );
    }

    public function store(
        Request $request,
        DonationService $donations,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            'donation_campaign_id' => ['required', 'integer', 'exists:donation_campaigns,id'],
            'amount' => [
                'required',
                'integer',
                'min:'.max(1, (int) config('atutu.donations.min_amount', 500)),
                'max:'.max(1, (int) config('atutu.donations.max_amount', 5000000)),
            ],
            'message' => ['nullable', 'string', 'max:300'],
            'anonymous' => ['nullable', 'boolean'],
        ]);

        $campaign = DonationCampaign::query()->findOrFail(
            (int) $validated['donation_campaign_id'],
        );

        if (! $campaign->isOpen()) {
            throw ValidationException::withMessages([
                'donation_campaign_id' => ['This campaign is closed and no longer accepts donations.'],
            ]);
        }

        $donation = $donations->donate($request->user(), $campaign, [
            'amount' => (int) $validated['amount'],
            'message' => $validated['message'] ?? null,
            'anonymous' => (bool) ($validated['anonymous'] ?? false),
        ]);

        $campaign = DonationCampaign::query()
            ->withSum([
                'donations as donations_sum_amount' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ], 'amount')
            ->withCount([
                'donations as donations_count' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ])
            ->withCount('updates')
            ->findOrFail($campaign->id);

        return response()->json([
            'donation' => (new DonationResource($donation))->resolve($request),
            'campaign' => (new DonationCampaignResource($campaign))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ], 201);
    }
}
