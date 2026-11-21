@php
    $currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK'));
    $discountTypes = [
        \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PERCENT => 'Percentage off',
        \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_FIXED => 'Fixed amount off',
        \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_BOGO => 'Buy one, get one',
        \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_FREE_ITEM => 'Free item',
        \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PACKAGE => 'Package deal',
        \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PROMO_CODE => 'Promo code',
        \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_CUSTOM => 'Custom offer',
    ];
    $methods = [
        \App\Modules\Mingalarpar\Models\MarketOffer::METHOD_QR => 'QR code scan',
        \App\Modules\Mingalarpar\Models\MarketOffer::METHOD_CODE => 'Coupon code',
        \App\Modules\Mingalarpar\Models\MarketOffer::METHOD_MERCHANT_SCAN => 'Merchant scans card',
        \App\Modules\Mingalarpar\Models\MarketOffer::METHOD_ONLINE => 'Online',
    ];
    $selectedLocations = array_map(
        'intval',
        (array) old('location_ids', $offer?->locations->pluck('id')->all() ?? []),
    );
@endphp

@if ($merchant->status !== 'approved')
    <div class="flash is-error" role="alert">
        Your merchant account must be approved before offers can be created.
    </div>
@endif

<form method="POST" action="{{ $action }}" enctype="multipart/form-data">
    @csrf
    @if ($formMethod !== 'POST')
        @method($formMethod)
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Offer details</h2>
            <a class="btn btn-muted btn-sm" href="{{ route('merchant.dashboard') }}#offers">Cancel</a>
        </div>

        <div class="form-grid">
            <div class="field full">
                <label for="title">Offer title</label>
                <input class="input @error('title') is-invalid @enderror" id="title" name="title" type="text" maxlength="160" value="{{ old('title', $offer?->title) }}" placeholder="e.g. 20% off dinner" required>
                @error('title')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="category_id">Category</label>
                <select class="select @error('category_id') is-invalid @enderror" id="category_id" name="category_id">
                    <option value="">Uncategorised</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected((int) old('category_id', $offer?->category_id) === $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                @error('category_id')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="discount_type">Discount type</label>
                <select class="select @error('discount_type') is-invalid @enderror" id="discount_type" name="discount_type" required>
                    @foreach ($discountTypes as $value => $label)
                        <option value="{{ $value }}" @selected(old('discount_type', $offer?->discount_type ?? \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PERCENT) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('discount_type')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="discount_value">Discount value</label>
                <input class="input @error('discount_value') is-invalid @enderror" id="discount_value" name="discount_value" type="number" min="0" step="1" value="{{ old('discount_value', $offer?->discount_value) }}" placeholder="20">
                <div class="field-help">Percent for percentage offers, amount in {{ \App\Modules\Wallet\Support\Money::label($currency) }} for fixed offers.</div>
                @error('discount_value')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="min_spend">Minimum spend ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                <input class="input @error('min_spend') is-invalid @enderror" id="min_spend" name="min_spend" type="number" min="0" step="1" value="{{ old('min_spend', $offer?->min_spend ?? 0) }}">
                @error('min_spend')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="max_discount">Maximum discount ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                <input class="input @error('max_discount') is-invalid @enderror" id="max_discount" name="max_discount" type="number" min="0" step="1" value="{{ old('max_discount', $offer?->max_discount) }}" placeholder="Optional cap">
                @error('max_discount')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="original_price">Original price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                <input class="input @error('original_price') is-invalid @enderror" id="original_price" name="original_price" type="number" min="0" step="1" value="{{ old('original_price', $offer?->original_price) }}">
                @error('original_price')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="discounted_price">Discounted price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                <input class="input @error('discounted_price') is-invalid @enderror" id="discounted_price" name="discounted_price" type="number" min="0" step="1" value="{{ old('discounted_price', $offer?->discounted_price) }}">
                @error('discounted_price')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="redemption_method">Redemption method</label>
                <select class="select @error('redemption_method') is-invalid @enderror" id="redemption_method" name="redemption_method" required>
                    @foreach ($methods as $value => $label)
                        <option value="{{ $value }}" @selected(old('redemption_method', $offer?->redemption_method ?? \App\Modules\Mingalarpar\Models\MarketOffer::METHOD_QR) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('redemption_method')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="max_redemptions">Total redemption cap</label>
                <input class="input @error('max_redemptions') is-invalid @enderror" id="max_redemptions" name="max_redemptions" type="number" min="1" step="1" value="{{ old('max_redemptions', $offer?->max_redemptions) }}" placeholder="Unlimited">
                @error('max_redemptions')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="per_member_limit">Per-cardholder limit</label>
                <input class="input @error('per_member_limit') is-invalid @enderror" id="per_member_limit" name="per_member_limit" type="number" min="0" step="1" value="{{ old('per_member_limit', $offer?->per_member_limit ?? 1) }}">
                <div class="field-help">0 means no limit per cardholder.</div>
                @error('per_member_limit')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="min_tier_rank">Minimum card tier</label>
                <select class="select @error('min_tier_rank') is-invalid @enderror" id="min_tier_rank" name="min_tier_rank">
                    <option value="0" @selected((int) old('min_tier_rank', $offer?->min_tier_rank ?? 0) === 0)>Any cardholder</option>
                    @foreach ($tiers as $tier)
                        <option value="{{ $tier->rank }}" @selected((int) old('min_tier_rank', $offer?->min_tier_rank ?? 0) === (int) $tier->rank)>{{ $tier->name }} and above</option>
                    @endforeach
                </select>
                @error('min_tier_rank')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field full">
                <label class="check" style="margin:0;">
                    <input type="hidden" name="requires_membership" value="0">
                    <input type="checkbox" name="requires_membership" value="1" @checked(old('requires_membership', $offer?->requires_membership ?? true))>
                    Only Mingalarpar cardholders can redeem this offer
                </label>
            </div>

            <div class="field full">
                <label for="cover_image">Cover image</label>
                @if ($coverPreviewUrl)
                    <div class="field-help">Current cover</div>
                    <img src="{{ $coverPreviewUrl }}" alt="Current cover" style="max-width:220px;border-radius:10px;margin:6px 0 10px;">
                @endif
                <input class="input @error('cover_image') is-invalid @enderror" id="cover_image" name="cover_image" type="file" accept="image/jpeg,image/png,image/webp">
                <div class="field-help">JPG, PNG or WebP, up to 5 MB. Square images look best in the app.{{ $offer ? ' Leave empty to keep the current cover.' : '' }}</div>
                <img id="cover-preview" alt="Cover preview" hidden style="max-width:220px;border-radius:10px;margin-top:8px;">
                @error('cover_image')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field full">
                <label for="description">Description</label>
                <textarea class="input @error('description') is-invalid @enderror" id="description" name="description" maxlength="5000" rows="4">{{ old('description', $offer?->description) }}</textarea>
                @error('description')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field full">
                <label for="terms">Terms and conditions</label>
                <textarea class="input @error('terms') is-invalid @enderror" id="terms" name="terms" maxlength="5000" rows="3">{{ old('terms', $offer?->terms) }}</textarea>
                @error('terms')<div class="field-error">{{ $message }}</div>@enderror
            </div>
        </div>
    </section>

    <section class="panel" style="margin-top:18px;">
        <div class="panel-head">
            <h2 class="panel-title">Schedule</h2>
            <span class="badge is-gray">Optional</span>
        </div>
        <div class="form-grid">
            <div class="field">
                <label for="starts_at">Starts at</label>
                <input class="input @error('starts_at') is-invalid @enderror" id="starts_at" name="starts_at" type="datetime-local" value="{{ old('starts_at', $offer?->starts_at?->format('Y-m-d\TH:i')) }}">
                @error('starts_at')<div class="field-error">{{ $message }}</div>@enderror
            </div>

            <div class="field">
                <label for="ends_at">Ends at</label>
                <input class="input @error('ends_at') is-invalid @enderror" id="ends_at" name="ends_at" type="datetime-local" value="{{ old('ends_at', $offer?->ends_at?->format('Y-m-d\TH:i')) }}">
                @error('ends_at')<div class="field-error">{{ $message }}</div>@enderror
            </div>
        </div>
    </section>

    <section class="panel" style="margin-top:18px;">
        <div class="panel-head">
            <h2 class="panel-title">Available at</h2>
            <span class="badge is-gray">{{ $locations->count() }} locations</span>
        </div>
        <div class="panel-body">
            @if ($locations->isEmpty())
                <p class="empty">No locations on file yet. Leave this empty to make the offer available at all branches.</p>
            @else
                <div class="check-grid">
                    @foreach ($locations as $location)
                        <label class="check-chip">
                            <input type="checkbox" name="location_ids[]" value="{{ $location->id }}" @checked(in_array($location->id, $selectedLocations, true))>
                            {{ $location->name }}
                        </label>
                    @endforeach
                </div>
                <p class="field-help">Leave all unchecked to make the offer available at every branch.</p>
            @endif
            @error('location_ids')<div class="field-error">{{ $message }}</div>@enderror
        </div>
    </section>

    <div class="form-actions" style="padding:18px 0 0;">
        <button class="btn" type="submit">{{ $submitLabel }}</button>
        <a class="btn btn-muted" href="{{ route('merchant.dashboard') }}#offers">Cancel</a>
    </div>
</form>

<script>
    (function () {
        const input = document.getElementById('cover_image');
        const preview = document.getElementById('cover-preview');
        if (!input || !preview) return;

        let objectUrl = null;

        input.addEventListener('change', () => {
            if (objectUrl) URL.revokeObjectURL(objectUrl);

            const file = input.files && input.files[0];
            if (!file) {
                preview.hidden = true;
                preview.removeAttribute('src');
                return;
            }

            objectUrl = URL.createObjectURL(file);
            preview.src = objectUrl;
            preview.hidden = false;
        });
    })();
</script>
