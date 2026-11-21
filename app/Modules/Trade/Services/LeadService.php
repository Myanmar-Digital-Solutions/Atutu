<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeadService
{
    public function __construct(
        private readonly RfqService $rfqs,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function browse(array $filters): LengthAwarePaginator
    {
        $limit = max(1, (int) config('atutu.trades.list_limit', 30));

        return TradeListing::query()
            ->leads()
            ->visible()
            ->with(['seller', 'organization', 'convertedRfq'])
            ->when(! empty($filters['lead_type']), fn (Builder $query) => $query->where('lead_type', $filters['lead_type']))
            ->when(! empty($filters['category']), fn (Builder $query) => $query->where('category', $filters['category']))
            ->when(! empty($filters['location']), fn (Builder $query) => $query->where('location', 'like', '%'.$filters['location'].'%'))
            ->when(! empty($filters['q']), function (Builder $query) use ($filters): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $filters['q'])).'%';
                $query->where(fn (Builder $inner) => $inner
                    ->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term));
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('created_at')
            ->paginate((int) ($filters['limit'] ?? $limit));
    }

    /**
     * Turn a qualified buy/sell lead into a draft RFQ owned by the buyer's
     * organization. The source lead is linked so the original poster can be
     * notified and the funnel stays traceable.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function convertToRfq(
        User $buyer,
        TradeListing $listing,
        TradeOrganization $buyerOrganization,
        array $attributes = [],
    ): TradeRfq {
        if ($listing->lead_type === null) {
            throw ValidationException::withMessages([
                'listing' => ['Only trade leads can be converted into an RFQ.'],
            ]);
        }

        if (! $listing->isOpen()) {
            throw ValidationException::withMessages([
                'listing' => ['This lead is no longer open.'],
            ]);
        }

        if ($listing->isOwnedBy($buyer) || (int) ($listing->organization_id ?? 0) === (int) $buyerOrganization->id) {
            throw ValidationException::withMessages([
                'listing' => ['You cannot convert your own lead into an RFQ.'],
            ]);
        }

        if ($listing->converted_rfq_id !== null) {
            throw ValidationException::withMessages([
                'listing' => ['This lead has already been converted into an RFQ.'],
            ]);
        }

        $inquiry = null;

        if (! empty($attributes['inquiry_id'])) {
            $inquiry = TradeInquiry::query()
                ->whereKey((int) $attributes['inquiry_id'])
                ->where('trade_listing_id', $listing->id)
                ->where('user_id', $buyer->id)
                ->first();

            if ($inquiry === null) {
                throw ValidationException::withMessages([
                    'inquiry_id' => ['That inquiry does not belong to you.'],
                ]);
            }
        }

        $quantity = max(1, (int) ($attributes['quantity'] ?? $listing->quantity ?? 1));

        $rfq = DB::transaction(function () use ($buyer, $listing, $buyerOrganization, $attributes, $inquiry, $quantity): TradeRfq {
            $rfq = $this->rfqs->create($buyer, $buyerOrganization, [
                'title' => mb_substr((string) ($attributes['title'] ?? $listing->title), 0, 180),
                'description' => $attributes['description'] ?? $listing->description,
                'category' => $listing->category,
                'currency' => $listing->currency,
                'destination_country' => $attributes['destination_country'] ?? null,
                'destination_city' => $attributes['destination_city'] ?? $listing->location,
                'visibility' => $attributes['visibility'] ?? TradeRfq::VISIBILITY_PUBLIC,
                'source_listing_id' => $listing->id,
                'items' => [[
                    'name' => $listing->title,
                    'description' => $listing->description,
                    'quantity' => $quantity,
                    'unit' => $listing->unit,
                    'target_unit_price' => $listing->price,
                ]],
            ]);

            $listing->forceFill(['converted_rfq_id' => $rfq->id])->save();

            if ($inquiry !== null) {
                $inquiry->forceFill([
                    'rfq_id' => $rfq->id,
                    'organization_id' => $buyerOrganization->id,
                    'status' => TradeInquiry::STATUS_CONVERTED,
                ])->save();
            }

            $this->audit->record($listing, 'lead.converted', $buyer, (int) $buyerOrganization->id, null, null, null, [
                'rfq_id' => $rfq->id,
            ]);

            return $rfq;
        });

        if (! empty($attributes['publish'])) {
            $rfq = $this->rfqs->publish($buyer, $rfq);
        }

        $this->notifications->notify(
            (int) $listing->user_id,
            'trade.lead_converted',
            'Your trade lead became an RFQ',
            $buyerOrganization->name.' converted your lead "'.$listing->title.'" into a request for quotation.',
            ['trade_listing_id' => $listing->id, 'trade_rfq_id' => $rfq->id],
        );

        return $rfq->refresh()->load(['items', 'sourceListing', 'categoryRef']);
    }
}
