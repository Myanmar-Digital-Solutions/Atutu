<?php

namespace App\Modules\Donations\Http\Controllers;

use App\Modules\Donations\Http\Resources\DonationCampaignResource;
use App\Modules\Donations\Http\Resources\DonationCampaignUpdateResource;
use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationCampaignUpdate;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DonationCampaignController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', Rule::in(DonationCampaign::CATEGORIES)],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['newest', 'ending', 'progress'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.donations.list_limit', 20));

        $query = DonationCampaign::query()
            ->visible()
            ->withSum($this->completedSum(), 'amount')
            ->withCount($this->completedCount())
            ->withCount('updates');

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('organization', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? null) {
            'ending' => $query->orderByRaw('ends_at IS NULL')->orderBy('ends_at')->orderByDesc('id'),
            'progress' => $query->orderByDesc('donations_sum_amount')->orderByDesc('id'),
            'newest' => $query->orderByDesc('id'),
            default => $query->orderByDesc('is_featured')->orderBy('position')->orderByDesc('id'),
        };

        $campaigns = $query->limit($limit)->get();
        $next = $campaigns->count() === $limit ? $campaigns->last()->id : null;

        return response()->json([
            'data' => $campaigns
                ->map(fn (DonationCampaign $campaign) => (new DonationCampaignResource($campaign))->resolve($request))
                ->values()
                ->all(),
            'meta' => ['next_before_id' => $next],
        ]);
    }

    public function show(Request $request, DonationCampaign $campaign): JsonResponse
    {
        if (! $campaign->is_active) {
            abort(404);
        }

        $campaign
            ->loadSum($this->completedSum(), 'amount')
            ->loadCount($this->completedCount())
            ->loadCount('updates')
            ->load(['updates' => fn ($query) => $query
                ->published()
                ->latest('published_at')
                ->latest('id')
                ->limit(5)])
            ->load(['donations' => fn ($query) => $query
                ->with('user')
                ->where('status', Donation::STATUS_COMPLETED)
                ->where('anonymous', false)
                ->latest('id')
                ->limit(8)]);

        return response()->json(
            (new DonationCampaignResource($campaign))->resolve($request),
        );
    }

    public function updates(Request $request, DonationCampaign $campaign): JsonResponse
    {
        if (! $campaign->is_active) {
            abort(404);
        }

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.donations.updates_limit', 20));

        $updates = $campaign->updates()
            ->published()
            ->when(isset($validated['before_id']), fn (Builder $query) => $query
                ->where('id', '<', (int) $validated['before_id']))
            ->latest('published_at')
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $updates
                ->map(fn (DonationCampaignUpdate $update) => (new DonationCampaignUpdateResource($update))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $updates->count() === $limit ? $updates->last()->id : null,
            ],
        ]);
    }

    public function leaderboard(Request $request, DonationCampaign $campaign): JsonResponse
    {
        if (! $campaign->is_active) {
            abort(404);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.donations.leaderboard_limit', 10));

        $rows = Donation::query()
            ->where('donation_campaign_id', $campaign->id)
            ->where('status', Donation::STATUS_COMPLETED)
            ->where('anonymous', false)
            ->selectRaw('user_id, SUM(amount) as total, COUNT(*) as donations')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();

        $users = User::query()
            ->whereIn('id', $rows->pluck('user_id'))
            ->get()
            ->keyBy('id');

        $viewer = $request->user();

        return response()->json([
            'data' => $rows
                ->map(fn ($row) => [
                    'rank' => 0,
                    'name' => $users->get((int) $row->user_id)?->displayName() ?? 'Supporter',
                    'amount' => (int) $row->total,
                    'donations' => (int) $row->donations,
                    'is_mine' => $viewer !== null && (int) $viewer->id === (int) $row->user_id,
                ])
                ->values()
                ->map(function (array $row, int $index): array {
                    $row['rank'] = $index + 1;

                    return $row;
                })
                ->all(),
            'meta' => [
                'campaign_id' => $campaign->id,
                'currency' => $campaign->currency,
            ],
        ]);
    }

    /**
     * @return array<string, \Closure(Builder): void>
     */
    private function completedSum(): array
    {
        return [
            'donations as donations_sum_amount' => fn (Builder $query) => $query
                ->where('status', Donation::STATUS_COMPLETED),
        ];
    }

    /**
     * @return array<string, \Closure(Builder): void>
     */
    private function completedCount(): array
    {
        return [
            'donations as donations_count' => fn (Builder $query) => $query
                ->where('status', Donation::STATUS_COMPLETED),
        ];
    }
}
