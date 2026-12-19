<div class="form-grid">
    <div class="field">
        <label for="promo-kind-{{ $promotion?->id ?: 'new' }}">Shape</label>
        <select class="select" id="promo-kind-{{ $promotion?->id ?: 'new' }}" name="kind" required>
            <option value="free_day" @selected(old('kind', $promotion?->kind ?? 'free_day') === 'free_day')>Free day — claim it, no charge</option>
            <option value="price" @selected(old('kind', $promotion?->kind) === 'price')>Price offer — a dated discount</option>
        </select>
    </div>
    <div class="field">
        <label for="promo-book-{{ $promotion?->id ?: 'new' }}">Title</label>
        <select class="select" id="promo-book-{{ $promotion?->id ?: 'new' }}" name="product_id" required>
            @foreach ($books as $book)
                <option value="{{ $book->id }}" @selected((int) old('product_id', $promotion?->product_id ?? 0) === (int) $book->id)>
                    {{ \Illuminate\Support\Str::limit($book->name, 70) }} — {{ number_format((int) $book->price) }}
                </option>
            @endforeach
        </select>
        <div class="field-help">Every offer names one title, so nothing gives the whole catalogue away by accident.</div>
    </div>
    <div class="field">
        <label for="promo-weekday-{{ $promotion?->id ?: 'new' }}">Free weekday</label>
        <select class="select" id="promo-weekday-{{ $promotion?->id ?: 'new' }}" name="weekday">
            <option value="">Every day it is switched on</option>
            @foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $index => $label)
                <option value="{{ $index }}" @selected((int) old('weekday', $promotion?->weekday ?? $settings['weekday']) === $index)>{{ $label }}</option>
            @endforeach
        </select>
        <div class="field-help">Only used by a free day. The published offer is Friday.</div>
    </div>
    <div class="field">
        <label for="promo-price-{{ $promotion?->id ?: 'new' }}">Offer price</label>
        <input class="input" id="promo-price-{{ $promotion?->id ?: 'new' }}" name="price" type="number" min="0" max="100000000"
               value="{{ old('price', $promotion?->price ?? ($promotion ? '' : 50)) }}" placeholder="Must be below the listed price">
        <div class="field-help">{{ $settings['currency'] }}. Ignored for a free day, which costs nothing.</div>
    </div>
    <div class="field">
        <label for="promo-starts-{{ $promotion?->id ?: 'new' }}">Starts</label>
        <input class="input" id="promo-starts-{{ $promotion?->id ?: 'new' }}" type="datetime-local" name="starts_at"
               value="{{ old('starts_at', $promotion?->starts_at?->format('Y-m-d\TH:i')) }}">
    </div>
    <div class="field">
        <label for="promo-ends-{{ $promotion?->id ?: 'new' }}">Ends</label>
        <input class="input" id="promo-ends-{{ $promotion?->id ?: 'new' }}" type="datetime-local" name="ends_at"
               value="{{ old('ends_at', $promotion?->ends_at?->format('Y-m-d\TH:i')) }}">
        <div class="field-help">A discount expires on its own — nothing to remember the old price back with.</div>
    </div>
    <div class="field">
        <label for="promo-title-{{ $promotion?->id ?: 'new' }}">Label</label>
        <input class="input" id="promo-title-{{ $promotion?->id ?: 'new' }}" name="title" maxlength="160" required
               value="{{ old('title', $promotion?->title) }}" placeholder="Free Friday">
    </div>
    <div class="field">
        <label for="promo-title-my-{{ $promotion?->id ?: 'new' }}">Label (Myanmar)</label>
        <input class="input" id="promo-title-my-{{ $promotion?->id ?: 'new' }}" name="title_my" maxlength="200"
               value="{{ old('title_my', $promotion?->title_my) }}" placeholder="သောကာရိုက် အခမဲ့">
    </div>
    <div class="field">
        <label for="promo-position-{{ $promotion?->id ?: 'new' }}">Order shown</label>
        <input class="input" id="promo-position-{{ $promotion?->id ?: 'new' }}" name="position" type="number" min="0" max="10000"
               value="{{ old('position', $promotion?->position ?? 0) }}">
    </div>
    <div class="field">
        <label>Availability</label>
        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $promotion?->is_active ?? true))>
            Switch this offer on
        </label>
    </div>
</div>
