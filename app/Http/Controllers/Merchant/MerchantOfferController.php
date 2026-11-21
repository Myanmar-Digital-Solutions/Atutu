<?php

namespace App\Http\Controllers\Merchant;

use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\Mingalarpar\Services\MarketMerchantService;
use App\Modules\Mingalarpar\Support\MarketOfferImageStorage;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MerchantOfferController extends Controller
{
    public function create(Request $request, MarketMerchantService $merchants): View
    {
        return view('merchant.offers.create', $this->formData($request, $merchants) + [
            'offer' => null,
            'coverPreviewUrl' => null,
        ]);
    }

    public function edit(
        Request $request,
        MarketOffer $offer,
        MarketMerchantService $merchants,
        MarketOfferImageStorage $images,
    ): View {
        $offer = $merchants->offerFor($request->user(), $offer);

        return view('merchant.offers.edit', $this->formData($request, $merchants) + [
            'offer' => $offer,
            'coverPreviewUrl' => $images->url($offer->cover_url),
        ]);
    }

    public function store(
        Request $request,
        MarketMerchantService $merchants,
        MarketOfferImageStorage $images,
    ): RedirectResponse {
        $validated = $this->validateOffer($request);
        $this->assertDiscount($validated);
        $this->assertDates($validated);

        $validated['requires_membership'] = $request->boolean('requires_membership');

        $offer = $merchants->createOffer(
            $request->user(),
            $validated,
            null,
            $validated['location_ids'] ?? null,
        );

        if ($request->hasFile('cover_image')) {
            $offer->forceFill([
                'cover_url' => $images->store($request->file('cover_image'), $offer),
            ])->save();
        }

        return redirect(route('merchant.dashboard').'#offers')
            ->with('status', '“'.$offer->title.'” saved as a draft. Submit it for review when you are ready.');
    }

    public function update(
        Request $request,
        MarketOffer $offer,
        MarketMerchantService $merchants,
        MarketOfferImageStorage $images,
    ): RedirectResponse {
        $merchants->offerFor($request->user(), $offer);

        $validated = $this->validateOffer($request);
        $this->assertDiscount($validated);
        $this->assertDates($validated);

        $validated['requires_membership'] = $request->boolean('requires_membership');

        $wasStatus = $offer->status;

        $offer = $merchants->updateOffer(
            $request->user(),
            $offer,
            $validated,
            null,
            $validated['location_ids'] ?? [],
        );

        if ($request->hasFile('cover_image')) {
            $previous = $offer->cover_url;

            $offer->forceFill([
                'cover_url' => $images->store($request->file('cover_image'), $offer),
            ])->save();

            if ($previous !== null && ! str_starts_with((string) $previous, 'http')) {
                $images->delete($previous);
            }
        }

        $status = '“'.$offer->title.'” updated.';

        if ($offer->status === MarketOffer::STATUS_PENDING && $wasStatus !== $offer->status) {
            $status .= ' Changes to a live offer return it to the Atutu review queue.';
        }

        return redirect(route('merchant.dashboard').'#offers')->with('status', $status);
    }

    public function submit(Request $request, MarketOffer $offer, MarketMerchantService $merchants): RedirectResponse
    {
        $offer = $merchants->submitOffer($request->user(), $offer);

        return redirect(route('merchant.dashboard').'#offers')
            ->with('status', '“'.$offer->title.'” submitted for Atutu review.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(Request $request, MarketMerchantService $merchants): array
    {
        return [
            'merchant' => $merchants->merchantFor($request->user()),
            'categories' => MarketCategory::query()
                ->where('is_active', true)
                ->orderBy('position')
                ->orderBy('name')
                ->get(['id', 'name']),
            'locations' => $merchants->locations($request->user()),
            'tiers' => MingalarparTier::query()
                ->where('is_active', true)
                ->orderBy('rank')
                ->get(['name', 'rank']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateOffer(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'category_id' => ['nullable', 'integer', 'exists:mingalarpar_market_categories,id'],
            'description' => ['nullable', 'string', 'max:5000'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'discount_type' => ['required', Rule::in(MarketOffer::DISCOUNT_TYPES)],
            'discount_value' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'original_price' => ['nullable', 'integer', 'min:0'],
            'discounted_price' => ['nullable', 'integer', 'min:0'],
            'max_discount' => ['nullable', 'integer', 'min:0'],
            'min_spend' => ['nullable', 'integer', 'min:0'],
            'redemption_method' => ['required', Rule::in(MarketOffer::REDEMPTION_METHODS)],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'per_member_limit' => ['nullable', 'integer', 'min:0'],
            'requires_membership' => ['sometimes', 'boolean'],
            'min_tier_rank' => ['nullable', 'integer', 'between:0,5'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'cover_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'location_ids' => ['nullable', 'array'],
            'location_ids.*' => ['integer', 'min:1', 'exists:mingalarpar_market_locations,id'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertDiscount(array $validated): void
    {
        $type = $validated['discount_type'];

        if ($type !== MarketOffer::DISCOUNT_CUSTOM && ! array_key_exists('discount_value', $validated)) {
            throw ValidationException::withMessages([
                'discount_value' => 'A discount value is required for this discount type.',
            ]);
        }

        if ($type === MarketOffer::DISCOUNT_PERCENT && (int) ($validated['discount_value'] ?? 0) > 100) {
            throw ValidationException::withMessages([
                'discount_value' => 'A percentage discount cannot exceed 100.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertDates(array $validated): void
    {
        $startsAt = $validated['starts_at'] ?? null;
        $endsAt = $validated['ends_at'] ?? null;

        if ($startsAt !== null && $endsAt !== null && Carbon::parse($endsAt)->lte(Carbon::parse($startsAt))) {
            throw ValidationException::withMessages([
                'ends_at' => 'The offer must end after it starts.',
            ]);
        }
    }
}
