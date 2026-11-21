<?php

namespace App\Modules\Donations\Http\Controllers;

use App\Modules\Shared\Support\Csv;

use App\Modules\Donations\Http\Resources\DonationCampaignResource;
use App\Modules\Donations\Http\Resources\DonationCampaignUpdateResource;
use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationCampaignUpdate;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Donations\Services\DonationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DonationAdminController extends Controller
{
    private const STATE_ALL = 'all';

    private const STATES = [
        DonationCampaign::STATE_ACTIVE,
        DonationCampaign::STATE_PAUSED,
        DonationCampaign::STATE_CLOSED,
        DonationCampaign::STATE_ENDED,
    ];

    public function campaigns(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in([self::STATE_ALL, ...self::STATES])],
            'sort' => ['nullable', Rule::in(['newest', 'ending', 'raised', 'progress'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 40);

        $campaigns = $this->campaignQuery($validated)
            ->with('creator')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $campaigns
                ->map(fn (DonationCampaign $campaign) => (new DonationCampaignResource($campaign))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $campaigns->count() === $limit ? $campaigns->last()->id : null,
            ],
        ]);
    }

    public function storeCampaign(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateCampaign($request, true);

        $campaign = DonationCampaign::query()->create([
            ...$this->campaignAttributes($validated),
            'slug' => $this->uniqueSlug($validated['slug'] ?? null, (string) $validated['title']),
            'created_by' => $request->user()->id,
        ]);

        // DB-level defaults (is_active, currency…) are not backfilled onto the
        // in-memory model, so reload before resolving state.
        return response()->json([
            'campaign' => (new DonationCampaignResource(
                $campaign->fresh()->loadCount('updates'),
            ))->resolve($request),
        ], 201);
    }

    public function updateCampaign(Request $request, DonationCampaign $campaign): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateCampaign($request, false, $campaign);

        $attributes = $this->campaignAttributes($validated);

        if (array_key_exists('slug', $validated) && trim((string) $validated['slug']) !== '') {
            $attributes['slug'] = $this->uniqueSlug(
                $validated['slug'],
                (string) ($validated['title'] ?? $campaign->title),
                $campaign->id,
            );
        }

        $campaign->fill($attributes)->save();

        return response()->json([
            'campaign' => (new DonationCampaignResource(
                $campaign->fresh()->loadCount('updates'),
            ))->resolve($request),
        ]);
    }

    public function updateCampaignStatus(
        Request $request,
        DonationCampaign $campaign,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['pause', 'resume', 'close', 'reopen', 'feature', 'unfeature'])],
        ]);

        $now = now();

        switch ($validated['action']) {
            case 'pause':
                $campaign->forceFill(['paused_at' => $now])->save();
                break;
            case 'resume':
                $campaign->forceFill(['paused_at' => null])->save();
                break;
            case 'close':
                $campaign->forceFill([
                    'closed_at' => $now,
                    'is_active' => false,
                ])->save();

                DonationRecurringPlan::query()
                    ->where('donation_campaign_id', $campaign->id)
                    ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                    ->update([
                        'status' => DonationRecurringPlan::STATUS_PAUSED,
                        'paused_at' => $now,
                    ]);
                break;
            case 'reopen':
                $campaign->forceFill([
                    'closed_at' => null,
                    'paused_at' => null,
                    'is_active' => true,
                ])->save();
                break;
            case 'feature':
                $campaign->forceFill(['is_featured' => true])->save();
                break;
            case 'unfeature':
                $campaign->forceFill(['is_featured' => false])->save();
                break;
        }

        $audit->log('admin.donation_campaign_'.$validated['action'], $request->user(), $campaign, [
            'state' => $campaign->fresh()->state(),
        ]);

        return response()->json([
            'campaign' => (new DonationCampaignResource(
                $campaign->fresh()->loadCount('updates'),
            ))->resolve($request),
        ]);
    }

    public function storeUpdate(Request $request, DonationCampaign $campaign): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:5000'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'published_at' => ['nullable', 'date'],
        ]);

        $update = $campaign->updates()->create([
            'created_by' => $request->user()->id,
            'title' => $validated['title'],
            'body' => $validated['body'] ?? null,
            'image_url' => $validated['image_url'] ?? null,
            'published_at' => $validated['published_at'] ?? now(),
        ]);

        return response()->json([
            'update' => (new DonationCampaignUpdateResource($update))->resolve($request),
        ], 201);
    }

    public function destroyUpdate(Request $request, DonationCampaignUpdate $update, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $audit->log('admin.donation_update_deleted', $request->user(), $update, [
            'campaign_id' => $update->donation_campaign_id,
        ]);

        $update->delete();

        return response()->json(null, 204);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'integer', 'exists:donation_campaigns,id'],
            'status' => ['nullable', Rule::in(Donation::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 40);

        $donations = $this->donationQuery($validated)
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $donations
                ->map(fn (Donation $donation) => $this->donationPayload($donation))
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $donations->count() === $limit ? $donations->last()->id : null,
            ],
        ]);
    }

    public function recurring(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(DonationRecurringPlan::STATUSES)],
            'campaign_id' => ['nullable', 'integer', 'exists:donation_campaigns,id'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 40);

        $plans = DonationRecurringPlan::query()
            ->with(['user', 'campaign', 'lastDonation'])
            ->when(isset($validated['status']), fn (Builder $query) => $query
                ->where('status', $validated['status']))
            ->when(isset($validated['campaign_id']), fn (Builder $query) => $query
                ->where('donation_campaign_id', (int) $validated['campaign_id']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query
                ->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $plans
                ->map(fn (DonationRecurringPlan $plan) => $this->planPayload($plan))
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $plans->count() === $limit ? $plans->last()->id : null,
            ],
        ]);
    }

    public function metrics(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $campaigns = DonationCampaign::query();
        $completed = Donation::query()->where('status', Donation::STATUS_COMPLETED);

        $raised = (int) (clone $completed)->sum('amount');
        $refunded = (int) Donation::query()
            ->where('status', Donation::STATUS_REFUNDED)
            ->sum('amount');

        $goalReached = (int) DonationCampaign::query()
            ->whereNotNull('goal_reached_at')
            ->count();

        $topCampaigns = DonationCampaign::query()
            ->withSum([
                'donations as donations_sum_amount' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ], 'amount')
            ->withCount([
                'donations as donations_count' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ])
            ->orderByDesc('donations_sum_amount')
            ->limit(5)
            ->get()
            ->map(fn (DonationCampaign $campaign) => [
                'id' => $campaign->id,
                'title' => $campaign->title,
                'raised' => (int) $campaign->donations_sum_amount,
                'donations' => (int) $campaign->donations_count,
                'goal_amount' => (int) $campaign->goal_amount,
            ]);

        $series = [];

        for ($day = Carbon::today()->subDays(13); $day->lte(Carbon::today()); $day->addDay()) {
            $series[$day->toDateString()] = [
                'label' => $day->format('M j'),
                'amount' => 0,
                'donations' => 0,
            ];
        }

        $daily = Donation::query()
            ->where('status', Donation::STATUS_COMPLETED)
            ->where('created_at', '>=', Carbon::today()->subDays(13))
            ->selectRaw('DATE(created_at) as day, SUM(amount) as amount, COUNT(*) as donations')
            ->groupBy('day')
            ->get();

        foreach ($daily as $row) {
            $day = (string) $row->day;

            if (isset($series[$day])) {
                $series[$day]['amount'] = (int) $row->amount;
                $series[$day]['donations'] = (int) $row->donations;
            }
        }

        return response()->json([
            'data' => [
                'campaigns' => [
                    'total' => (clone $campaigns)->count(),
                    'active' => DonationCampaign::query()->visible()->count(),
                    'paused' => DonationCampaign::query()->whereNotNull('paused_at')->count(),
                    'closed' => DonationCampaign::query()->where(fn (Builder $query) => $query
                        ->whereNotNull('closed_at')
                        ->orWhere('is_active', false))->count(),
                    'goal_reached' => $goalReached,
                ],
                'donations' => [
                    'total' => (clone $completed)->count(),
                    'raised' => $raised,
                    'average' => (int) ((clone $completed)->count() > 0
                        ? round($raised / max(1, (clone $completed)->count()))
                        : 0),
                    'donors' => (int) (clone $completed)->distinct()->count('user_id'),
                    'refunded_count' => Donation::query()
                        ->where('status', Donation::STATUS_REFUNDED)
                        ->count(),
                    'refunded_amount' => $refunded,
                ],
                'recurring' => [
                    'active' => DonationRecurringPlan::query()
                        ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                        ->count(),
                    'paused' => DonationRecurringPlan::query()
                        ->where('status', DonationRecurringPlan::STATUS_PAUSED)
                        ->count(),
                    'cancelled' => DonationRecurringPlan::query()
                        ->where('status', DonationRecurringPlan::STATUS_CANCELLED)
                        ->count(),
                ],
                'updates' => DonationCampaignUpdate::query()->count(),
                'currency' => (string) config('atutu.donations.currency', 'MMK'),
                'series' => array_values($series),
                'top_campaigns' => $topCampaigns,
            ],
        ]);
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'integer', 'exists:donation_campaigns,id'],
            'status' => ['nullable', Rule::in(Donation::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $rows = $this->donationQuery($validated)
            ->latest('id')
            ->cursor()
            ->map(fn (Donation $donation) => [
                $donation->id,
                $donation->reference,
                $donation->donation_campaign_id,
                $donation->campaign?->title,
                $donation->user_id,
                $donation->user?->displayName(),
                $donation->user?->phone,
                $donation->amount,
                $donation->currency,
                $donation->status,
                $donation->anonymous ? 'yes' : 'no',
                $donation->recurring_plan_id,
                optional($donation->refunded_at)->toDateTimeString(),
                $donation->refund_reason,
                optional($donation->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.donations_exported', $request->user(), null, $validated);

        return $this->csv(
            'atutu-donations-'.now()->format('Ymd-His').'.csv',
            [
                'ID',
                'Receipt',
                'Campaign ID',
                'Campaign',
                'Donor ID',
                'Donor',
                'Phone',
                'Amount',
                'Currency',
                'Status',
                'Anonymous',
                'Recurring plan',
                'Refunded at',
                'Refund reason',
                'Created',
            ],
            $rows,
        );
    }

    public function refund(
        Request $request,
        Donation $donation,
        DonationService $donations,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $refunded = $donations->refund(
            $donation,
            $request->user(),
            $validated['reason'] ?? null,
        );

        $audit->log('admin.donation_refunded', $request->user(), $refunded, [
            'amount' => $refunded->amount,
            'reference' => $refunded->reference,
            'reason' => $validated['reason'] ?? null,
        ]);

        return response()->json([
            'donation' => $this->donationPayload($refunded),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function campaignQuery(array $filters): Builder
    {
        $state = $filters['state'] ?? self::STATE_ALL;
        $sort = $filters['sort'] ?? 'newest';

        $query = DonationCampaign::query()
            ->withSum([
                'donations as donations_sum_amount' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ], 'amount')
            ->withCount([
                'donations as donations_count' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ])
            ->withCount('updates');

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('organization', 'like', $term)
                    ->orWhere('slug', 'like', $term);
            });
        }

        match ($state) {
            DonationCampaign::STATE_ACTIVE => $query->visible(),
            DonationCampaign::STATE_PAUSED => $query->whereNotNull('paused_at'),
            DonationCampaign::STATE_CLOSED => $query->where(fn (Builder $query) => $query
                ->whereNotNull('closed_at')
                ->orWhere('is_active', false)),
            DonationCampaign::STATE_ENDED => $query->whereNotNull('ends_at')
                ->where('ends_at', '<', now()),
            default => null,
        };

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        match ($sort) {
            'ending' => $query->orderByRaw('ends_at IS NULL')->orderBy('ends_at')->orderByDesc('id'),
            'raised' => $query->orderByDesc('donations_sum_amount')->orderByDesc('id'),
            'progress' => $query->orderByRaw('CASE WHEN goal_amount > 0 THEN (donations_sum_amount * 1.0 / goal_amount) ELSE 0 END DESC')
                ->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function donationQuery(array $filters): Builder
    {
        return Donation::query()
            ->with(['campaign', 'user', 'refundedBy'])
            ->when(isset($filters['campaign_id']), fn (Builder $query) => $query
                ->where('donation_campaign_id', (int) $filters['campaign_id']))
            ->when(isset($filters['status']), fn (Builder $query) => $query
                ->where('status', $filters['status']))
            ->when(isset($filters['q']) && trim((string) $filters['q']) !== '', function (Builder $query) use ($filters): void {
                $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
                $query->where(function (Builder $query) use ($term): void {
                    $query->where('reference', 'like', $term)
                        ->orWhereHas('user', fn (Builder $query) => $query
                            ->where('name', 'like', $term)
                            ->orWhere('phone', 'like', $term));
                });
            })
            ->when(isset($filters['before_id']), fn (Builder $query) => $query
                ->where('id', '<', (int) $filters['before_id']))
            ->latest('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function donationPayload(Donation $donation): array
    {
        return [
            'id' => $donation->id,
            'reference' => $donation->reference,
            'amount' => (int) $donation->amount,
            'currency' => $donation->currency,
            'status' => $donation->status,
            'anonymous' => (bool) $donation->anonymous,
            'message' => $donation->message,
            'recurring_plan_id' => $donation->recurring_plan_id,
            'donor' => [
                'id' => $donation->user_id,
                'name' => $donation->user?->displayName(),
                'phone' => $donation->user?->phone,
            ],
            'campaign' => $donation->campaign === null ? null : [
                'id' => $donation->campaign->id,
                'title' => $donation->campaign->title,
                'slug' => $donation->campaign->slug,
            ],
            'refunded_at' => optional($donation->refunded_at)->toIso8601String(),
            'refunded_by' => $donation->refunded_by,
            'refund_reason' => $donation->refund_reason,
            'created_at' => optional($donation->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function planPayload(DonationRecurringPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'amount' => (int) $plan->amount,
            'currency' => $plan->currency,
            'frequency' => $plan->frequency,
            'status' => $plan->status,
            'anonymous' => (bool) $plan->anonymous,
            'message' => $plan->message,
            'next_run_at' => optional($plan->next_run_at)->toIso8601String(),
            'last_run_at' => optional($plan->last_run_at)->toIso8601String(),
            'last_donation_id' => $plan->last_donation_id,
            'failures' => (int) $plan->failures,
            'paused_at' => optional($plan->paused_at)->toIso8601String(),
            'cancelled_at' => optional($plan->cancelled_at)->toIso8601String(),
            'donor' => [
                'id' => $plan->user_id,
                'name' => $plan->user?->displayName(),
                'phone' => $plan->user?->phone,
            ],
            'campaign' => $plan->campaign === null ? null : [
                'id' => $plan->campaign->id,
                'title' => $plan->campaign->title,
                'state' => $plan->campaign->state(),
            ],
            'created_at' => optional($plan->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCampaign(Request $request, bool $creating, ?DonationCampaign $campaign = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$required, 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:180', Rule::unique('donation_campaigns', 'slug')->ignore($campaign?->id)],
            'organization' => [$required, 'string', 'max:160'],
            'category' => ['nullable', Rule::in(DonationCampaign::CATEGORIES)],
            'description' => ['nullable', 'string', 'max:5000'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'goal_amount' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'ends_at' => ['nullable', 'date'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function campaignAttributes(array $validated): array
    {
        $attributes = [];

        foreach ([
            'title',
            'organization',
            'category',
            'description',
            'image_url',
            'goal_amount',
            'currency',
            'ends_at',
            'is_featured',
            'is_active',
            'position',
        ] as $key) {
            if (! array_key_exists($key, $validated)) {
                continue;
            }

            if ($validated[$key] === null && in_array($key, [
                'category',
                'goal_amount',
                'currency',
                'is_featured',
                'is_active',
                'position',
            ], true)) {
                continue;
            }

            $attributes[$key] = $validated[$key];
        }

        if (array_key_exists('currency', $attributes) && $attributes['currency'] !== null) {
            $attributes['currency'] = strtoupper((string) $attributes['currency']);
        }

        return $attributes;
    }

    private function uniqueSlug(?string $slug, string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug !== null && trim($slug) !== '' ? $slug : $title);

        if ($base === '') {
            $base = 'campaign';
        }

        $candidate = $base;
        $suffix = 2;

        while (DonationCampaign::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, fn (Builder $query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @param  iterable<int, list<string|int|float|null>>  $rows
     */
    private function csv(string $filename, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, Csv::row($header));

            foreach ($rows as $row) {
                fputcsv($handle, Csv::row($row));
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }
}
