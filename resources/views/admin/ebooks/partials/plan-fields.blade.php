<div class="form-grid">
    <div class="field">
        <label for="plan-name-{{ $plan?->id ?: 'new' }}">Name</label>
        <input class="input" id="plan-name-{{ $plan?->id ?: 'new' }}" name="name" maxlength="120" required
               value="{{ old('name', $plan?->name) }}" placeholder="Four books, fortnightly">
    </div>
    <div class="field">
        <label for="plan-name-my-{{ $plan?->id ?: 'new' }}">Myanmar name</label>
        <input class="input" id="plan-name-my-{{ $plan?->id ?: 'new' }}" name="name_my" maxlength="160"
               value="{{ old('name_my', $plan?->name_my) }}" placeholder="လေးအုပ်၊ နှစ်ပတ်">
    </div>
    <div class="field">
        <label for="plan-kind-{{ $plan?->id ?: 'new' }}">Shape</label>
        <select class="select" id="plan-kind-{{ $plan?->id ?: 'new' }}" name="kind" required>
            <option value="per_title" @selected(old('kind', $plan?->kind ?? 'per_title') === 'per_title')>Per title — one book, billed by the day</option>
            <option value="club" @selected(old('kind', $plan?->kind) === 'club')>Club window — several titles, billed once</option>
        </select>
    </div>
    <div class="field">
        <label for="plan-rate-{{ $plan?->id ?: 'new' }}">Daily rate</label>
        <input class="input" id="plan-rate-{{ $plan?->id ?: 'new' }}" name="daily_rate" type="number" step="0.01" min="0.01" max="100000" required
               value="{{ old('daily_rate', $plan?->daily_rate ?? $defaults['daily_rate']) }}">
        <div class="field-help">A rate, not a charge — 37.50 stays exact until the cycle is collected.</div>
    </div>
    <div class="field">
        <label for="plan-days-{{ $plan?->id ?: 'new' }}">Days per cycle</label>
        <input class="input" id="plan-days-{{ $plan?->id ?: 'new' }}" name="period_days" type="number" min="1" max="365" required
               value="{{ old('period_days', $plan?->period_days ?? $defaults['period_days']) }}">
    </div>
    <div class="field">
        <label for="plan-titles-{{ $plan?->id ?: 'new' }}">Titles opened</label>
        <input class="input" id="plan-titles-{{ $plan?->id ?: 'new' }}" name="title_limit" type="number" min="0" max="200" required
               value="{{ old('title_limit', $plan?->title_limit ?? ($plan?->isClub() ? $defaults['club_titles'] : 1)) }}">
        <div class="field-help">A per-title loan always opens one book.</div>
    </div>
    <div class="field">
        <label for="plan-price-{{ $plan?->id ?: 'new' }}">Fixed cycle price (optional)</label>
        <input class="input" id="plan-price-{{ $plan?->id ?: 'new' }}" name="price" type="number" min="0" max="100000000"
               value="{{ old('price', $plan?->price ?: '') }}" placeholder="0 = derive from the rate">
        <div class="field-help">Leave blank to charge rate × days × titles, so repricing the day rate moves this plan too.</div>
    </div>
    <div class="field">
        <label for="plan-currency-{{ $plan?->id ?: 'new' }}">Currency</label>
        <input class="input" id="plan-currency-{{ $plan?->id ?: 'new' }}" name="currency" maxlength="3" size="3"
               value="{{ old('currency', $plan?->currency ?? $defaults['currency']) }}">
    </div>
    <div class="field">
        <label for="plan-position-{{ $plan?->id ?: 'new' }}">Order shown</label>
        <input class="input" id="plan-position-{{ $plan?->id ?: 'new' }}" name="position" type="number" min="0" max="10000"
               value="{{ old('position', $plan?->position ?? 0) }}">
    </div>
    <div class="field">
        <label for="plan-desc-{{ $plan?->id ?: 'new' }}">Blurb</label>
        <input class="input" id="plan-desc-{{ $plan?->id ?: 'new' }}" name="description" maxlength="400"
               value="{{ old('description', $plan?->description) }}" placeholder="Shown on the borrowing rates screen">
    </div>
    <div class="field">
        <label for="plan-desc-my-{{ $plan?->id ?: 'new' }}">Blurb (Myanmar)</label>
        <input class="input" id="plan-desc-my-{{ $plan?->id ?: 'new' }}" name="description_my" maxlength="400"
               value="{{ old('description_my', $plan?->description_my) }}" placeholder="မြန်မာလို ရှင်းပြချက်">
    </div>
    <div class="field">
        <label>Availability</label>
        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $plan?->is_active ?? true))>
            Offer this plan to members
        </label>
    </div>
</div>
