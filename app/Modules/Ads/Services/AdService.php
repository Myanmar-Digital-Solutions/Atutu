<?php

namespace App\Modules\Ads\Services;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Ads\Models\AdDailyMetric;
use App\Modules\Ads\Models\AdViewer;
use App\Modules\Chat\Models\Message;
use App\Modules\Devices\Models\Device;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Moments\Models\MomentComment;
use App\Modules\Moments\Models\MomentReaction;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly LocationResolver $locations,
        private readonly LoyaltyService $loyalty,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $locations = [['value' => null, 'label' => 'All locations', 'multiplier' => 1.0]];

        foreach ((array) config('atutu.ads.locations', []) as $name => $multiplier) {
            $locations[] = [
                'value' => $name,
                'label' => $name,
                'multiplier' => (float) $multiplier,
            ];
        }

        $audiences = [];
        $labels = [
            AdCampaign::AUDIENCE_EVERYONE => 'Everyone',
            AdCampaign::AUDIENCE_ACTIVE => 'Recently active',
            AdCampaign::AUDIENCE_ENGAGED => 'Engaged users',
        ];

        foreach ((array) config('atutu.ads.audiences', []) as $value => $multiplier) {
            $audiences[] = [
                'value' => $value,
                'label' => $labels[$value] ?? Str::headline($value),
                'multiplier' => (float) $multiplier,
            ];
        }

        return [
            'slot' => (string) config('atutu.ads.slot', AdCampaign::SLOT_MINI_APPS),
            'size' => (string) config('atutu.ads.size', '300x30'),
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
            'base_cpm' => $this->baseCpm(),
            'min_budget' => $this->minBudget(),
            'max_budget' => $this->maxBudget(),
            'min_days' => (int) config('atutu.ads.min_days', 1),
            'max_days' => (int) config('atutu.ads.max_days', 90),
            'estimated_frequency' => (float) config('atutu.ads.estimated_frequency', 2.5),
            'frequency_cap_minutes' => max(1, (int) config('atutu.ads.frequency_cap_minutes', 30)),
            'require_review' => $this->requiresReview(),
            'max_active_campaigns' => $this->maxActiveCampaigns(),
            'locations' => $locations,
            'audiences' => $audiences,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function quote(int $budget, ?string $location, string $audience): array
    {
        $location = $this->normalizeLocation($location);
        $audience = $this->normalizeAudience($audience);
        $cpm = $this->cpm($location, $audience);
        $impressions = $cpm > 0 ? (int) floor($budget / $cpm * 1000) : 0;
        $frequency = max(1.0, (float) config('atutu.ads.estimated_frequency', 2.5));

        return [
            'budget' => $budget,
            'location' => $location,
            'audience' => $audience,
            'cpm' => $cpm,
            'estimated_impressions' => $impressions,
            'estimated_reach' => (int) round($impressions / $frequency),
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
        ];
    }

    public function cpm(?string $location, string $audience): int
    {
        $locationMultiplier = (float) (((array) config('atutu.ads.locations', []))[$location] ?? 1.0);
        $audienceMultiplier = (float) (((array) config('atutu.ads.audiences', []))[$audience] ?? 1.0);

        return max(1, (int) round($this->baseCpm() * $locationMultiplier * $audienceMultiplier));
    }

    /**
     * @param  array{headline: string, tagline?: ?string, link_url: string, target_location?: ?string, target_audience: string, budget: int, duration_days: int}  $data
     */
    public function create(User $user, array $data, ?UploadedFile $image = null): AdCampaign
    {
        $this->assertCanCreate($user);

        $disk = (string) config('atutu.ads.image_disk', 'public');
        $imagePath = $image?->store('ads/'.$user->id, $disk);
        $headline = trim($data['headline']);
        $tagline = isset($data['tagline']) && trim((string) $data['tagline']) !== ''
            ? trim((string) $data['tagline'])
            : null;
        $location = $this->normalizeLocation($data['target_location'] ?? null);
        $audience = $this->normalizeAudience($data['target_audience']);
        $budget = (int) $data['budget'];
        $days = max(1, (int) $data['duration_days']);
        $cpm = $this->cpm($location, $audience);
        $status = $this->requiresReview()
            ? AdCampaign::STATUS_PENDING
            : AdCampaign::STATUS_ACTIVE;

        try {
            /** @var AdCampaign $ad */
            $ad = DB::transaction(function () use (
                $user,
                $headline,
                $tagline,
                $imagePath,
                $data,
                $location,
                $audience,
                $budget,
                $cpm,
                $days,
                $status,
            ): AdCampaign {
                /** @var AdCampaign $ad */
                $ad = AdCampaign::query()->create([
                    'user_id' => $user->id,
                    'slot' => (string) config('atutu.ads.slot', AdCampaign::SLOT_MINI_APPS),
                    'size' => (string) config('atutu.ads.size', '300x30'),
                    'headline' => $headline,
                    'tagline' => $tagline,
                    'image_path' => $imagePath,
                    'link_url' => trim($data['link_url']),
                    'duration_days' => $days,
                    'target_location' => $location,
                    'target_audience' => $audience,
                    'budget' => $budget,
                    'cpm' => $cpm,
                    'spent' => 0,
                    'status' => $status,
                    'starts_at' => now(),
                    'ends_at' => now()->addDays($days),
                ]);

                $this->wallets->debit(
                    $user,
                    $budget,
                    WalletTransaction::REASON_AD_PURCHASE,
                    $ad,
                    'Ad campaign: '.$headline,
                    ['campaign_id' => $ad->id],
                );

                return $ad;
            });
        } catch (Throwable $exception) {
            if ($imagePath !== null) {
                Storage::disk($disk)->delete($imagePath);
            }

            throw $exception;
        }

        $this->notifySubmitted($ad, $status);

        return $ad;
    }

    public function serve(User $viewer, string $slot): ?AdCampaign
    {
        $candidates = AdCampaign::query()
            ->deliverable()
            ->where('slot', $slot)
            ->where('user_id', '!=', $viewer->id)
            ->orderBy('impressions_count')
            ->orderBy('id')
            ->limit(50)
            ->get();

        foreach ($candidates as $candidate) {
            if (! $this->targets($candidate, $viewer)) {
                continue;
            }

            if ($this->recordImpression($candidate, $viewer)) {
                return $candidate->refresh();
            }
        }

        return null;
    }

    public function recordClick(User $viewer, AdCampaign $ad): void
    {
        DB::transaction(function () use ($viewer, $ad): void {
            /** @var AdViewer|null $row */
            $row = AdViewer::query()
                ->where('ad_campaign_id', $ad->id)
                ->where('user_id', $viewer->id)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw ValidationException::withMessages([
                    'ad' => ['This ad was not served to you.'],
                ]);
            }

            if ($row->clicked_at === null) {
                $row->forceFill(['clicked_at' => now()])->save();
                AdCampaign::query()->whereKey($ad->id)->increment('clicks_count');
                $this->recordDailyMetrics($ad, 0, 0, 1, 0);
            }
        });
    }

    public function cancel(AdCampaign $ad): AdCampaign
    {
        $refunded = 0;

        /** @var AdCampaign $cancelled */
        $cancelled = DB::transaction(function () use ($ad, &$refunded): AdCampaign {
            /** @var AdCampaign $locked */
            $locked = AdCampaign::query()->whereKey($ad->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [
                AdCampaign::STATUS_ACTIVE,
                AdCampaign::STATUS_PAUSED,
                AdCampaign::STATUS_PENDING,
            ], true)) {
                throw ValidationException::withMessages([
                    'ad' => ['Only active, paused or pending campaigns can be cancelled.'],
                ]);
            }

            $locked->status = AdCampaign::STATUS_CANCELLED;
            $locked->paused_at = null;
            $locked->save();

            $refunded = $this->refundRemaining($locked);

            return $locked;
        });

        $this->notifyState(
            $cancelled,
            'ad.cancelled',
            'Campaign cancelled',
            '"'.$cancelled->headline.'" was cancelled. '
                .$this->formatMoney($refunded).' of unspent budget was returned to your wallet.',
            ['refunded' => $refunded],
        );

        return $cancelled;
    }

    public function pause(AdCampaign $ad): AdCampaign
    {
        /** @var AdCampaign $paused */
        $paused = DB::transaction(function () use ($ad): AdCampaign {
            /** @var AdCampaign $locked */
            $locked = AdCampaign::query()->whereKey($ad->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AdCampaign::STATUS_ACTIVE) {
                throw ValidationException::withMessages([
                    'ad' => ['Only active campaigns can be paused.'],
                ]);
            }

            $locked->status = AdCampaign::STATUS_PAUSED;
            $locked->paused_at = now();
            $locked->save();

            return $locked;
        });

        $this->notifyState(
            $paused,
            'ad.paused',
            'Campaign paused',
            '"'.$paused->headline.'" is paused. Delivery and billing are on hold.',
        );

        return $paused;
    }

    public function resume(AdCampaign $ad): AdCampaign
    {
        /** @var AdCampaign $resumed */
        $resumed = DB::transaction(function () use ($ad): AdCampaign {
            /** @var AdCampaign $locked */
            $locked = AdCampaign::query()->whereKey($ad->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AdCampaign::STATUS_PAUSED) {
                throw ValidationException::withMessages([
                    'ad' => ['Only paused campaigns can be resumed.'],
                ]);
            }

            $pausedFor = $locked->paused_at === null
                ? 0
                : max(0, now()->getTimestamp() - $locked->paused_at->getTimestamp());

            $locked->status = AdCampaign::STATUS_ACTIVE;
            $locked->paused_at = null;

            if ($pausedFor > 0 && $locked->ends_at !== null) {
                $locked->ends_at = $locked->ends_at->copy()->addSeconds($pausedFor);
            }

            $locked->save();

            return $locked;
        });

        $this->notifyState(
            $resumed,
            'ad.resumed',
            'Campaign resumed',
            '"'.$resumed->headline.'" is delivering again.',
        );

        return $resumed;
    }

    public function approve(AdCampaign $ad, ?User $reviewer = null): AdCampaign
    {
        /** @var AdCampaign $approved */
        $approved = DB::transaction(function () use ($ad, $reviewer): AdCampaign {
            /** @var AdCampaign $locked */
            $locked = AdCampaign::query()->whereKey($ad->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AdCampaign::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'ad' => ['Only pending campaigns can be approved.'],
                ]);
            }

            $locked->status = AdCampaign::STATUS_ACTIVE;
            $locked->starts_at = now();
            $locked->ends_at = now()->addDays(max(1, (int) $locked->duration_days));
            $locked->reviewed_at = now();
            $locked->reviewed_by = $reviewer?->id;
            $locked->review_note = null;
            $locked->paused_at = null;
            $locked->save();

            return $locked;
        });

        $this->notifyState(
            $approved,
            'ad.approved',
            'Campaign approved',
            '"'.$approved->headline.'" was approved and is now live.',
        );

        return $approved;
    }

    public function reject(AdCampaign $ad, string $reason, ?User $reviewer = null): AdCampaign
    {
        $reason = trim($reason);
        $refunded = 0;

        /** @var AdCampaign $rejected */
        $rejected = DB::transaction(function () use ($ad, $reason, $reviewer, &$refunded): AdCampaign {
            /** @var AdCampaign $locked */
            $locked = AdCampaign::query()->whereKey($ad->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AdCampaign::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'ad' => ['Only pending campaigns can be rejected.'],
                ]);
            }

            $locked->status = AdCampaign::STATUS_REJECTED;
            $locked->reviewed_at = now();
            $locked->reviewed_by = $reviewer?->id;
            $locked->review_note = $reason !== '' ? $reason : null;
            $locked->save();

            $refunded = $this->refundRemaining($locked);

            return $locked;
        });

        $this->notifyState(
            $rejected,
            'ad.rejected',
            'Campaign rejected',
            ($reason !== '' ? $reason.' ' : '')
                .$this->formatMoney($refunded).' of budget was returned to your wallet.',
            ['refunded' => $refunded],
        );

        return $rejected;
    }

    public function settleExpired(User $user): void
    {
        $candidates = AdCampaign::query()
            ->where('user_id', $user->id)
            ->where('status', AdCampaign::STATUS_ACTIVE)
            ->where(function ($query): void {
                $query->where('ends_at', '<=', now())
                    ->orWhereColumn('spent', '>=', 'budget');
            })
            ->get();

        foreach ($candidates as $candidate) {
            $this->settle($candidate);
        }
    }

    public function settleAll(): int
    {
        $settled = 0;

        AdCampaign::query()
            ->where('status', AdCampaign::STATUS_ACTIVE)
            ->where(function ($query): void {
                $query->where('ends_at', '<=', now())
                    ->orWhereColumn('spent', '>=', 'budget');
            })
            ->orderBy('id')
            ->chunkById(100, function ($campaigns) use (&$settled): void {
                foreach ($campaigns as $campaign) {
                    if ($this->settle($campaign)) {
                        $settled++;
                    }
                }
            });

        return $settled;
    }

    private function settle(AdCampaign $ad): bool
    {
        $refunded = 0;

        $settled = DB::transaction(function () use ($ad, &$refunded): bool {
            /** @var AdCampaign|null $locked */
            $locked = AdCampaign::query()->whereKey($ad->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== AdCampaign::STATUS_ACTIVE) {
                return false;
            }

            $finished = $locked->ends_at !== null && $locked->ends_at->isPast();
            $exhausted = $locked->spent >= $locked->budget;

            if (! $finished && ! $exhausted) {
                return false;
            }

            $locked->status = AdCampaign::STATUS_COMPLETED;
            $locked->save();

            $refunded = $this->refundRemaining($locked);

            return true;
        });

        if (! $settled) {
            return false;
        }

        $ad->refresh();

        if ($ad->user !== null) {
            $this->loyalty->awardSpend(
                $ad->user,
                (int) $ad->spent,
                LoyaltyTransaction::SOURCE_AD_CAMPAIGN,
                (int) $ad->id,
                'Ad campaign: '.$ad->headline,
            );
        }

        $this->notifications->notify(
            $ad->user_id,
            'ad.completed',
            'Campaign completed',
            $this->completedBody($ad, $refunded),
            [
                'ad_id' => $ad->id,
                'status' => AdCampaign::STATUS_COMPLETED,
                'refunded' => $refunded,
            ],
        );

        return true;
    }

    private function refundRemaining(AdCampaign $ad): int
    {
        $remaining = $ad->remainingBudget();

        if ($remaining <= 0) {
            return 0;
        }

        $this->wallets->credit(
            $ad->user,
            $remaining,
            WalletTransaction::REASON_AD_REFUND,
            $ad,
            'Ad refund: '.$ad->headline,
            ['campaign_id' => $ad->id, 'spent' => $ad->spent],
        );

        return $remaining;
    }

    private function recordImpression(AdCampaign $ad, User $viewer): bool
    {
        $completed = false;
        $delivered = false;

        DB::transaction(function () use ($ad, $viewer, &$completed, &$delivered): void {
            /** @var AdCampaign|null $locked */
            $locked = AdCampaign::query()->whereKey($ad->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isDeliverable()) {
                return;
            }

            $delivered = true;

            $cap = max(1, (int) config('atutu.ads.frequency_cap_minutes', 30));
            $countable = Cache::add(
                'ad-impression:'.$locked->id.':'.$viewer->id,
                true,
                now()->addMinutes($cap),
            );

            $impressions = 0;
            $reach = 0;
            $spend = 0;

            if ($countable) {
                $previousSpent = (int) $locked->spent;
                $locked->impressions_count = (int) $locked->impressions_count + 1;
                $locked->spent = intdiv($locked->impressions_count * (int) $locked->cpm + 999, 1000);
                $impressions = 1;
                $spend = max(0, (int) $locked->spent - $previousSpent);

                if ($locked->spent >= $locked->budget) {
                    $locked->status = AdCampaign::STATUS_COMPLETED;
                    $completed = true;
                }

                $locked->save();
            }

            $inserted = AdViewer::query()->insertOrIgnore([
                'ad_campaign_id' => $locked->id,
                'user_id' => $viewer->id,
                'first_seen_at' => now(),
            ]);

            if ($inserted > 0) {
                $locked->increment('reach_count');
                $reach = 1;
            }

            if ($impressions > 0 || $reach > 0 || $spend > 0) {
                $this->recordDailyMetrics($locked, $impressions, $reach, 0, $spend);
            }
        });

        if ($completed) {
            $ad->refresh();

            $this->notifications->notify(
                $ad->user_id,
                'ad.completed',
                'Campaign budget used',
                $this->completedBody($ad, 0),
                [
                    'ad_id' => $ad->id,
                    'status' => AdCampaign::STATUS_COMPLETED,
                    'refunded' => 0,
                ],
            );
        }

        return $delivered;
    }

    private function recordDailyMetrics(
        AdCampaign $ad,
        int $impressions,
        int $reach,
        int $clicks,
        int $spend,
    ): void {
        /** @var AdDailyMetric $metric */
        $metric = AdDailyMetric::query()->firstOrCreate(
            [
                'ad_campaign_id' => $ad->id,
                'day' => now()->toDateString(),
            ],
            [
                'impressions' => 0,
                'reach' => 0,
                'clicks' => 0,
                'spend' => 0,
            ],
        );

        if ($impressions > 0) {
            $metric->increment('impressions', $impressions);
        }

        if ($reach > 0) {
            $metric->increment('reach', $reach);
        }

        if ($clicks > 0) {
            $metric->increment('clicks', $clicks);
        }

        if ($spend > 0) {
            $metric->increment('spend', $spend);
        }
    }

    private function targets(AdCampaign $ad, User $viewer): bool
    {
        return $this->locationMatches($ad, $viewer) && $this->audienceMatches($ad, $viewer);
    }

    private function locationMatches(AdCampaign $ad, User $viewer): bool
    {
        $target = trim((string) $ad->target_location);

        if ($target === '') {
            return true;
        }

        $targetCity = $this->locations->normalizeCity($target);
        $viewerCity = $this->locations->cityForUser($viewer);

        if ($targetCity !== null && $viewerCity !== null) {
            return strcasecmp($targetCity, $viewerCity) === 0;
        }

        $location = trim((string) ($viewer->location ?? ''));

        if ($viewerCity !== null && $location === '') {
            $location = $viewerCity;
        }

        if ($location === '') {
            return false;
        }

        return Str::contains(Str::lower($location), Str::lower($target));
    }

    private function audienceMatches(AdCampaign $ad, User $viewer): bool
    {
        return match ($ad->target_audience) {
            // users.last_seen_at is refreshed by middleware on this very
            // request, so "active" relies on the device heartbeat instead.
            AdCampaign::AUDIENCE_ACTIVE => Device::query()
                ->where('user_id', $viewer->id)
                ->whereNull('uninstalled_at')
                ->where('last_seen_at', '>=', now()->subDays(7))
                ->exists(),
            AdCampaign::AUDIENCE_ENGAGED => $this->isEngaged($viewer),
            default => true,
        };
    }

    private function isEngaged(User $viewer): bool
    {
        $since = now()->subDays(30);

        return Message::query()->where('user_id', $viewer->id)->where('created_at', '>=', $since)->exists()
            || MomentReaction::query()->where('user_id', $viewer->id)->where('created_at', '>=', $since)->exists()
            || MomentComment::query()->where('user_id', $viewer->id)->where('created_at', '>=', $since)->exists();
    }

    private function assertCanCreate(User $user): void
    {
        $limit = $this->maxActiveCampaigns();

        if ($limit <= 0) {
            return;
        }

        $open = AdCampaign::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                AdCampaign::STATUS_PENDING,
                AdCampaign::STATUS_ACTIVE,
                AdCampaign::STATUS_PAUSED,
            ])
            ->count();

        if ($open >= $limit) {
            throw ValidationException::withMessages([
                'campaign' => [
                    'You already have '.$limit.' open campaigns. Cancel or wait for one to finish before creating another.',
                ],
            ]);
        }
    }

    private function notifySubmitted(AdCampaign $ad, string $status): void
    {
        if ($status === AdCampaign::STATUS_PENDING) {
            $this->notifications->notify(
                $ad->user_id,
                'ad.submitted',
                'Campaign submitted for review',
                '"'.$ad->headline.'" is waiting for approval before it starts delivering.',
                ['ad_id' => $ad->id, 'status' => $status],
            );

            $this->notifications->notifyAdmins(
                'ad.review_pending',
                'Ad campaign awaiting review',
                '"'.$ad->headline.'" was submitted and needs approval.',
                ['ad_id' => $ad->id, 'status' => $status],
            );

            return;
        }

        $this->notifications->notify(
            $ad->user_id,
            'ad.live',
            'Campaign is live',
            '"'.$ad->headline.'" is now delivering to targeted users.',
            ['ad_id' => $ad->id, 'status' => $status],
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function notifyState(
        AdCampaign $ad,
        string $type,
        string $title,
        string $body,
        array $extra = [],
    ): void {
        $this->notifications->notify(
            $ad->user_id,
            $type,
            $title,
            $body,
            array_merge([
                'ad_id' => $ad->id,
                'status' => $ad->status,
            ], $extra),
        );
    }

    private function completedBody(AdCampaign $ad, int $refunded): string
    {
        $delivery = number_format((int) $ad->impressions_count).' impressions and '
            .number_format((int) $ad->clicks_count).' clicks';

        if ($refunded > 0) {
            return '"'.$ad->headline.'" finished with '.$delivery.'. '
                .$this->formatMoney($refunded).' of unspent budget was refunded.';
        }

        return '"'.$ad->headline.'" used its full budget with '.$delivery.'.';
    }

    private function formatMoney(int $amount): string
    {
        return Money::format($amount, config('atutu.wallet.currency', 'ATT'));
    }

    private function normalizeLocation(?string $location): ?string
    {
        if ($location === null || trim($location) === '') {
            return null;
        }

        $normalized = trim($location);

        return array_key_exists($normalized, (array) config('atutu.ads.locations', []))
            ? $normalized
            : null;
    }

    private function normalizeAudience(string $audience): string
    {
        return array_key_exists($audience, (array) config('atutu.ads.audiences', []))
            ? $audience
            : AdCampaign::AUDIENCE_EVERYONE;
    }

    private function requiresReview(): bool
    {
        return (bool) config('atutu.ads.require_review', false);
    }

    private function maxActiveCampaigns(): int
    {
        return max(0, (int) config('atutu.ads.max_active_campaigns', 3));
    }

    private function baseCpm(): int
    {
        return max(1, (int) config('atutu.ads.base_cpm', 5000));
    }

    private function minBudget(): int
    {
        return max(1, (int) config('atutu.ads.min_budget', 5000));
    }

    private function maxBudget(): int
    {
        return max($this->minBudget(), (int) config('atutu.ads.max_budget', 10000000));
    }
}
