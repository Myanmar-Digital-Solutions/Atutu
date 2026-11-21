@extends('admin.layouts.app')

@section('title', 'Business plans')
@section('heading', 'Business accounts')
@section('subheading', 'Plans on sale, pricing and entitlements')

@section('content')
    @include('admin.business.partials.tabs')

    @php($currency = $stats['currency'])

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Plans</span>
            <span class="stat-value">{{ number_format($stats['plans']) }}</span>
            <span class="stat-hint">Created all-time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">On sale</span>
            <span class="stat-value">{{ number_format($stats['active_plans']) }}</span>
            <span class="stat-hint">Visible to sellers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Subscribers</span>
            <span class="stat-value">{{ number_format(array_sum($segments)) }}</span>
            <span class="stat-hint">Active on any plan</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">{{ $editingPlan ? 'Edit plan' : 'Create a plan' }}</h2>
                @if ($editingPlan)
                    <a class="btn btn-sm btn-muted" href="{{ route('admin.business.plans.index') }}">New plan</a>
                @else
                    <span class="badge is-gray">Wallet paid</span>
                @endif
            </div>
            <form method="POST" action="{{ $editingPlan ? route('admin.business.plans.update', $editingPlan) : route('admin.business.plans.store') }}">
                @csrf
                @if ($editingPlan)
                    @method('PUT')
                @endif
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label>Name</label>
                            <input class="input" name="name" value="{{ old('name', $editingPlan?->name) }}" required>
                        </div>
                        <div class="field">
                            <label>Slug</label>
                            <input class="input" name="slug" value="{{ old('slug', $editingPlan?->slug) }}" placeholder="auto">
                        </div>
                        <div class="field">
                            <label>Price</label>
                            <input class="input" type="number" min="0" name="price" value="{{ old('price', $editingPlan?->price ?? 0) }}" required>
                        </div>
                        <div class="field">
                            <label>Currency</label>
                            <input class="input" name="currency" maxlength="3" value="{{ old('currency', $editingPlan?->currency ?? $currency) }}">
                        </div>
                        <div class="field">
                            <label>Duration (days)</label>
                            <input class="input" type="number" min="1" name="duration_days" value="{{ old('duration_days', $editingPlan?->duration_days ?? 30) }}" required>
                        </div>
                        <div class="field">
                            <label>Max products</label>
                            <input class="input" type="number" min="0" name="max_products" value="{{ old('max_products', $editingPlan?->max_products) }}" placeholder="unlimited">
                        </div>
                        <div class="field">
                            <label>Broadcasts / month</label>
                            <input class="input" type="number" min="0" name="broadcast_monthly_limit" value="{{ old('broadcast_monthly_limit', $editingPlan?->broadcast_monthly_limit ?? 0) }}">
                        </div>
                        <div class="field">
                            <label>Channel slots</label>
                            <input class="input" type="number" min="0" name="channel_slots" value="{{ old('channel_slots', $editingPlan?->channel_slots ?? 0) }}">
                        </div>
                        <div class="field">
                            <label>Position</label>
                            <input class="input" type="number" min="0" name="position" value="{{ old('position', $editingPlan?->position ?? 0) }}">
                        </div>
                        <div class="field full">
                            <label>Description</label>
                            <input class="input" name="description" value="{{ old('description', $editingPlan?->description) }}">
                        </div>
                        <div class="field full">
                            <label>Perks (one per line)</label>
                            <textarea class="input" name="perks" rows="3">{{ old('perks', implode("\n", $editingPlan?->perks ?? [])) }}</textarea>
                        </div>
                        <div class="field">
                            <label>Benefits</label>
                            <input type="hidden" name="verified_badge" value="0">
                            <label class="check" style="margin:0 0 6px;">
                                <input type="checkbox" name="verified_badge" value="1" @checked((bool) old('verified_badge', $editingPlan?->verified_badge))>
                                Verified badge
                            </label>
                            <input type="hidden" name="analytics" value="0">
                            <label class="check" style="margin:0;">
                                <input type="checkbox" name="analytics" value="1" @checked((bool) old('analytics', $editingPlan?->analytics))>
                                Advanced analytics
                            </label>
                        </div>
                        <div class="field">
                            <label>Status</label>
                            <input type="hidden" name="is_active" value="0">
                            <label class="check" style="margin:0;">
                                <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $editingPlan?->is_active ?? true))>
                                Available to sellers
                            </label>
                        </div>
                        <div class="field full">
                            <button class="btn btn-primary" type="submit">{{ $editingPlan ? 'Save plan' : 'Create plan' }}</button>
                        </div>
                    </div>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Plan mix</h2>
                <span class="badge is-gray">Active subscribers</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', [
                    'series' => collect($segments)->map(fn ($value, $label) => ['label' => $label, 'value' => $value])->values()->all(),
                    'label' => 'Active subscriptions',
                ])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Plans</h2>
            <span class="badge is-gray">{{ number_format($stats['active_plans']) }} active</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th class="num">Price</th>
                        <th class="num">Duration</th>
                        <th class="num">Products</th>
                        <th class="num">Broadcasts</th>
                        <th>Benefits</th>
                        <th class="num">Subscribers</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($plans as $plan)
                        @php($planSubscribers = $segments[$plan->name] ?? 0)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $plan->name }}</div>
                                <div class="cell-sub mono">{{ $plan->slug }}</div>
                            </td>
                            <td class="num">{{ number_format((int) $plan->price) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($plan->currency) }}</span></td>
                            <td class="num">{{ $plan->duration_days }} days</td>
                            <td class="num">{{ $plan->max_products === null ? '∞' : number_format((int) $plan->max_products) }}</td>
                            <td class="num">{{ number_format((int) $plan->broadcast_monthly_limit) }}</td>
                            <td>
                                <div style="display:flex;gap:4px;flex-wrap:wrap;">
                                    @if ($plan->verified_badge)
                                        <span class="badge is-blue">Badge</span>
                                    @endif
                                    @if ($plan->analytics)
                                        <span class="badge is-violet">Analytics</span>
                                    @endif
                                    @if ((int) $plan->channel_slots > 0)
                                        <span class="badge is-gray">{{ $plan->channel_slots }} channels</span>
                                    @endif
                                </div>
                            </td>
                            <td class="num">{{ number_format($planSubscribers) }}</td>
                            <td>
                                <span class="badge {{ $plan->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $plan->is_active ? 'Active' : 'Paused' }}
                                </span>
                            </td>
                            <td>
                                <div style="display:flex;gap:6px;">
                                    <a class="btn btn-sm" href="{{ route('admin.business.plans.index', ['edit_plan' => $plan->id]) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.business.plans.toggle', $plan) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $plan->is_active ? 'Pause' : 'Activate' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No plans yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
