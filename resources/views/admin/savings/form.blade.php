@extends('admin.layouts.app')

@section('title', 'Edit savings plan')
@section('heading', 'Savings')
@section('subheading', $plan->name.' · '.ucfirst($plan->type).' · '.($plan->term_days > 0 ? $plan->term_days.' days' : 'no lock'))

@section('content')
    @include('admin.savings.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ route('admin.savings.update', $plan) }}">
            @csrf
            @method('PUT')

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
                    <label for="interest_percent">Interest rate (%)</label>
                    <input class="input" id="interest_percent" type="number" step="0.0001" min="0" max="100" name="interest_percent" value="{{ old('interest_percent', rtrim(rtrim(number_format($plan->interest_bps / 100, 4), '0'), '.')) }}" required>
                    <div class="cell-sub">
                        {{ $plan->interest_basis === 'annual' ? 'Annual rate, accrued daily.' : 'Total rate earned across the full term.' }}
                    </div>
                </div>
                <div class="field">
                    <label for="min_amount">Minimum amount</label>
                    <input class="input" id="min_amount" type="number" min="1" name="min_amount" value="{{ old('min_amount', $plan->min_amount) }}" required>
                </div>
                <div class="field">
                    <label for="max_amount">Maximum amount</label>
                    <input class="input" id="max_amount" type="number" min="1" name="max_amount" value="{{ old('max_amount', $plan->max_amount) }}" placeholder="No limit">
                </div>
                <div class="field">
                    <label for="sort_order">Sort order</label>
                    <input class="input" id="sort_order" type="number" min="0" max="1000" name="sort_order" value="{{ old('sort_order', $plan->sort_order) }}">
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="255">{{ old('description', $plan->description) }}</textarea>
                </div>
            </div>

            <div class="form-actions" style="align-items:center;">
                <input type="hidden" name="allow_early_withdrawal" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="allow_early_withdrawal" value="1" @checked((bool) old('allow_early_withdrawal', $plan->allow_early_withdrawal))>
                    Allow early withdrawal
                </label>
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $plan->is_active))>
                    Available to customers
                </label>
                <button class="btn btn-primary" type="submit">Save changes</button>
                <a class="btn btn-muted" href="{{ route('admin.savings.plans.index') }}">Cancel</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-body">
            <p class="cell-sub" style="margin:0;">
                Existing accounts keep the rate, term and limits that were active when they were opened.
                This form only changes which rate new accounts receive.
            </p>
        </div>
    </section>
@endsection
