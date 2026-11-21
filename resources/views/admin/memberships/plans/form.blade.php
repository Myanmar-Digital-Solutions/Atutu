@extends('admin.layouts.app')

@section('title', $plan->exists ? 'Edit membership plan' : 'New membership plan')
@section('heading', 'Memberships')
@section('subheading', ($plan->exists ? 'Edit membership plan · '.$plan->name : 'New membership plan · Set the price and perks for a membership tier'))

@section('content')
    @include('admin.memberships.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ $plan->exists ? route('admin.memberships.update', $plan) : route('admin.memberships.store') }}">
            @csrf
            @if ($plan->exists)
                @method('PUT')
            @endif

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name', $plan->name) }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input mono" id="slug" type="text" name="slug" value="{{ old('slug', $plan->slug) }}" maxlength="140" placeholder="auto-generated">
                </div>
                <div class="field">
                    <label for="price">Price</label>
                    <input class="input" id="price" type="number" name="price" value="{{ old('price', $plan->price) }}" min="0" required>
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input mono" id="currency" type="text" name="currency" value="{{ old('currency', $plan->currency) }}" maxlength="3" required>
                </div>
                <div class="field">
                    <label for="duration_days">Paid period (days)</label>
                    <input class="input" id="duration_days" type="number" name="duration_days" value="{{ old('duration_days', $plan->duration_days) }}" min="1" max="3650" required>
                </div>
                <div class="field">
                    <label for="trial_days">Trial days</label>
                    <input class="input" id="trial_days" type="number" name="trial_days" value="{{ old('trial_days', $plan->trial_days ?? 0) }}" min="0" max="365">
                    <div class="cell-sub">Free days added before the paid period. First membership only.</div>
                </div>
                <div class="field">
                    <label for="discount_percent">Checkout discount (%)</label>
                    <input class="input" id="discount_percent" type="number" name="discount_percent" value="{{ old('discount_percent', $plan->discount_percent) }}" min="0" max="100" required>
                </div>
                <div class="field">
                    <label for="min_spend_for_discount">Min spend for discount</label>
                    <input class="input" id="min_spend_for_discount" type="number" name="min_spend_for_discount" value="{{ old('min_spend_for_discount', $plan->min_spend_for_discount ?? 0) }}" min="0">
                    <div class="cell-sub">Cart subtotal needed before the member discount applies. 0 = always.</div>
                </div>
                <div class="field">
                    <label for="max_discount_amount">Max discount per order</label>
                    <input class="input" id="max_discount_amount" type="number" name="max_discount_amount" value="{{ old('max_discount_amount', $plan->max_discount_amount) }}" min="0" placeholder="no cap">
                    <div class="cell-sub">Cap the total member discount on a single order. Blank = uncapped.</div>
                </div>
                <div class="field">
                    <label for="yearly_discount_percent">Yearly billing discount (%)</label>
                    <input class="input" id="yearly_discount_percent" type="number" name="yearly_discount_percent" value="{{ old('yearly_discount_percent', $plan->yearly_discount_percent ?? 17) }}" min="0" max="100">
                    <div class="cell-sub">Applied when a member pays for 12 months upfront.</div>
                </div>
                <div class="field">
                    <label for="points_multiplier">Points multiplier</label>
                    <input class="input" id="points_multiplier" type="number" step="0.01" name="points_multiplier" value="{{ old('points_multiplier', $plan->points_multiplier) }}" min="0" max="10" required>
                </div>
                <div class="field">
                    <label for="tier_level">Tier level</label>
                    <input class="input" id="tier_level" type="number" name="tier_level" value="{{ old('tier_level', $plan->tier_level ?? 0) }}" min="0" max="100">
                    <div class="cell-sub">Higher levels sit above lower ones when comparing plans.</div>
                </div>
                <div class="field">
                    <label for="position">Position</label>
                    <input class="input" id="position" type="number" name="position" value="{{ old('position', $plan->position) }}" min="0" max="1000">
                </div>
                <div class="field full">
                    <div class="price-preview" id="plan-preview" aria-live="polite"></div>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="500">{{ old('description', $plan->description) }}</textarea>
                </div>
                <div class="field full">
                    <label for="perks">Perks (one per line)</label>
                    <textarea class="input" id="perks" name="perks" rows="4" maxlength="2000">{{ old('perks', implode("\n", $plan->perks ?? [])) }}</textarea>
                </div>
            </div>

            <div class="form-actions" style="align-items:center;">
                <input type="hidden" name="free_shipping" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="free_shipping" value="1" @checked((bool) old('free_shipping', $plan->free_shipping ?? false))>
                    Free shipping
                </label>
                <input type="hidden" name="is_featured" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_featured" value="1" @checked((bool) old('is_featured', $plan->is_featured ?? false))>
                    Featured plan
                </label>
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $plan->is_active ?? true))>
                    Available to customers
                </label>
                <button class="btn btn-primary" type="submit">{{ $plan->exists ? 'Save changes' : 'Create plan' }}</button>
                <a class="btn btn-muted" href="{{ route('admin.memberships.plans') }}">Cancel</a>
            </div>
        </form>
    </section>

    <script>
        (function () {
            var preview = document.getElementById('plan-preview');
            if (!preview) {
                return;
            }

            var fields = {
                price: document.getElementById('price'),
                currency: document.getElementById('currency'),
                duration: document.getElementById('duration_days'),
                trial: document.getElementById('trial_days'),
                discount: document.getElementById('discount_percent'),
                minSpend: document.getElementById('min_spend_for_discount'),
                maxDiscount: document.getElementById('max_discount_amount'),
                yearly: document.getElementById('yearly_discount_percent')
            };

            function num(el, fallback) {
                var value = el ? parseFloat(el.value) : NaN;
                return isNaN(value) || value < 0 ? fallback : value;
            }

            function money(amount, currency) {
                var rounded = Math.round(amount * 100) / 100;
                return rounded.toLocaleString(undefined, { maximumFractionDigits: 2 }) + ' ' + currency;
            }

            function render() {
                var currency = (fields.currency && fields.currency.value.trim()) || 'MMK';
                var price = num(fields.price, 0);
                var days = Math.max(1, Math.round(num(fields.duration, 30)));
                var trial = Math.round(num(fields.trial, 0));
                var percent = Math.min(100, num(fields.discount, 0));
                var minSpend = Math.round(num(fields.minSpend, 0));
                var maxDiscount = fields.maxDiscount && fields.maxDiscount.value !== '' ? num(fields.maxDiscount, 0) : null;
                var yearlyDiscount = Math.min(100, num(fields.yearly, 0));

                var yearlyGross = price * 12;
                var yearlyPrice = Math.round(yearlyGross * (100 - yearlyDiscount) / 100);
                var savings = yearlyGross - yearlyPrice;
                var perDay = Math.floor(price / days);

                var rows = [];
                rows.push('<div class="preview-row"><span>Monthly</span><strong>' + money(price, currency) + '</strong></div>');
                rows.push('<div class="preview-row"><span>Yearly (' + yearlyDiscount + '% off)</span><strong>' + money(yearlyPrice, currency) + '</strong>'
                    + (savings > 0 ? ' <span class="preview-note">save ' + money(savings, currency) + '</span>' : '') + '</div>');
                rows.push('<div class="preview-row"><span>Effective</span><strong>' + money(perDay, currency) + ' / day</strong></div>');

                if (trial > 0) {
                    rows.push('<div class="preview-row"><span>Trial</span><strong>' + trial + ' free day' + (trial === 1 ? '' : 's') + ' before billing</strong></div>');
                }

                var discountText;
                if (percent <= 0) {
                    discountText = 'No member discount on orders';
                } else {
                    discountText = percent + '% off orders';
                    if (minSpend > 0) {
                        discountText += ' over ' + money(minSpend, currency);
                    }
                    if (maxDiscount !== null) {
                        discountText += ', capped at ' + money(maxDiscount, currency);
                    }
                }
                rows.push('<div class="preview-row"><span>Checkout perk</span><strong>' + discountText + '</strong></div>');

                preview.innerHTML = rows.join('');
            }

            Object.keys(fields).forEach(function (key) {
                if (fields[key]) {
                    fields[key].addEventListener('input', render);
                    fields[key].addEventListener('change', render);
                }
            });

            render();
        })();
    </script>
@endsection
