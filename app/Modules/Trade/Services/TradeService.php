<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TradeService
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function currency(): string
    {
        return (string) config('atutu.trades.currency', 'MMK');
    }

    public function defaultExpiryDays(): int
    {
        return max(1, (int) config('atutu.trades.default_expiry_days', 30));
    }

    public function maxExpiryDays(): int
    {
        return max($this->defaultExpiryDays(), (int) config('atutu.trades.max_expiry_days', 180));
    }

    public function maxImages(): int
    {
        return max(1, (int) config('atutu.trades.max_images', 8));
    }

    public function imageMaxKb(): int
    {
        return max(256, (int) config('atutu.trades.image_max_kb', 5120));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $seller, array $attributes): TradeListing
    {
        $days = (int) ($attributes['expires_in_days'] ?? $this->defaultExpiryDays());
        $days = min(max(1, $days), $this->maxExpiryDays());

        $listing = TradeListing::query()->create([
            'user_id' => $seller->id,
            'title' => $attributes['title'],
            'slug' => $this->uniqueSlug($attributes['title']),
            'trade_type' => $attributes['trade_type'],
            'intent' => $attributes['intent'],
            'category' => $attributes['category'],
            'description' => $attributes['description'] ?? null,
            'quantity' => $attributes['quantity'] ?? null,
            'unit' => $attributes['unit'] ?? null,
            'price' => $attributes['price'] ?? null,
            'currency' => strtoupper($attributes['currency'] ?? $this->currency()),
            'min_order' => $attributes['min_order'] ?? null,
            'location' => $attributes['location'] ?? null,
            'contact_phone' => $attributes['contact_phone'] ?? null,
            'contact_email' => $attributes['contact_email'] ?? null,
            'image_url' => $attributes['image_url'] ?? null,
            'expires_at' => now()->addDays($days),
            'status' => TradeListing::STATUS_ACTIVE,
            'is_featured' => false,
            'views_count' => 0,
        ]);

        return $listing->refresh()->load('seller');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(TradeListing $listing, array $attributes): TradeListing
    {
        if (array_key_exists('expires_in_days', $attributes)) {
            $days = min(max(1, (int) $attributes['expires_in_days']), $this->maxExpiryDays());
            $attributes['expires_at'] = now()->addDays($days);
        }

        unset($attributes['expires_in_days']);

        if (isset($attributes['currency'])) {
            $attributes['currency'] = strtoupper($attributes['currency']);
        }

        $listing->fill($attributes)->save();

        return $listing->refresh()->load('seller');
    }

    public function close(TradeListing $listing): TradeListing
    {
        if ($listing->status !== TradeListing::STATUS_CLOSED) {
            $listing->forceFill(['status' => TradeListing::STATUS_CLOSED])->save();
        }

        return $listing->refresh()->load('seller');
    }

    public function touchViews(TradeListing $listing, ?User $viewer): void
    {
        if ($viewer !== null && $listing->isOwnedBy($viewer)) {
            return;
        }

        TradeListing::query()->whereKey($listing->id)->increment('views_count');
        $listing->views_count = (int) $listing->views_count + 1;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function inquire(User $buyer, TradeListing $listing, array $attributes): TradeInquiry
    {
        if ($listing->isOwnedBy($buyer)) {
            throw ValidationException::withMessages([
                'trade' => ['You cannot send an inquiry to your own trade listing.'],
            ]);
        }

        if (! $listing->isOpen()) {
            throw ValidationException::withMessages([
                'trade' => ['This trade listing is no longer accepting inquiries.'],
            ]);
        }

        if (TradeInquiry::query()
            ->where('trade_listing_id', $listing->id)
            ->where('user_id', $buyer->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'trade' => ['You have already sent an inquiry for this listing.'],
            ]);
        }

        try {
            $inquiry = TradeInquiry::query()->create([
                'trade_listing_id' => $listing->id,
                'user_id' => $buyer->id,
                'message' => $attributes['message'],
                'quantity' => $attributes['quantity'] ?? null,
                'offered_price' => $attributes['offered_price'] ?? null,
                'status' => TradeInquiry::STATUS_PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'trade' => ['You have already sent an inquiry for this listing.'],
            ]);
        }

        $this->notifications->notify(
            $listing->user_id,
            'trade.inquiry_received',
            'New trade inquiry',
            $buyer->displayName().' is interested in '.$listing->title.'.',
            [
                'trade_listing_id' => $listing->id,
                'trade_inquiry_id' => $inquiry->id,
            ],
        );

        return $inquiry->load(['listing', 'buyer']);
    }

    public function updateInquiryStatus(
        User $seller,
        TradeInquiry $inquiry,
        string $status,
    ): TradeInquiry {
        $inquiry->loadMissing('listing');

        if (! $inquiry->listing->isOwnedBy($seller)) {
            abort(403);
        }

        if (! in_array($status, TradeInquiry::STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose a valid inquiry status.'],
            ]);
        }

        if ($inquiry->status !== $status) {
            $inquiry->forceFill(['status' => $status])->save();

            $this->notifications->notify(
                $inquiry->user_id,
                'trade.inquiry_status',
                'Trade inquiry update',
                'Your inquiry for '.$inquiry->listing->title.' is now '.$status.'.',
                [
                    'trade_listing_id' => $inquiry->listing_id,
                    'trade_inquiry_id' => $inquiry->id,
                    'status' => $status,
                ],
            );
        }

        return $inquiry->refresh()->load(['listing', 'buyer']);
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $base = $base === '' ? 'trade' : $base;

        $slug = $base;
        $suffix = 2;

        while (TradeListing::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
