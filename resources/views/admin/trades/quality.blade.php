@extends('admin.layouts.app')

@section('title', 'Trade quality')
@section('heading', 'Trade')
@section('subheading', 'Samples and third-party inspections')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active providers</span>
            <span class="stat-value">{{ number_format($stats['providers']) }}</span>
            <span class="stat-hint">Inspection partners</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Open samples</span>
            <span class="stat-value">{{ number_format($stats['samples_open']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['samples_total']) }} total</span>
        </div>
        <div class="stat">
            <span class="stat-label">Open inspections</span>
            <span class="stat-value">{{ number_format($stats['inspections_open']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['inspections_total']) }} total</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <strong>Inspection providers</strong>
                <div class="cell-sub">One provider profile per organization. Coverage uses ISO country codes; leave blank for global.</div>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.trades.quality.providers.store') }}" style="padding:1rem">
            @csrf
            <div class="filters">
                <select class="select" name="organization_id" required>
                    <option value="">Select organization</option>
                    @foreach ($organizations as $organization)
                        <option value="{{ $organization->id }}">{{ $organization->name }}</option>
                    @endforeach
                </select>
                <input class="input" type="text" name="name" placeholder="Provider display name" required maxlength="160">
                <input class="input" type="text" name="coverage" placeholder="Coverage (MM, TH)" maxlength="500">
                <input class="input" type="number" name="base_fee" placeholder="Base fee" min="0" required>
                <input class="input" type="text" name="currency" placeholder="MMK" maxlength="3">
                <button class="btn" type="submit">Save provider</button>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Provider</th>
                        <th>Organization</th>
                        <th>Coverage</th>
                        <th>Base fee</th>
                        <th>Inspections</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($providers as $provider)
                        <tr>
                            <td class="cell-main">{{ $provider->name }}</td>
                            <td class="cell-sub">{{ $provider->organization?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ implode(', ', (array) ($provider->coverage ?? [])) ?: 'Global' }}</td>
                            <td class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format((int) $provider->base_fee, $provider->currency) }}</td>
                            <td class="cell-sub">{{ number_format($provider->inspections_count) }}</td>
                            <td>
                                <span class="badge {{ $provider->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $provider->is_active ? 'Active' : 'Inactive' }}
                                </span>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.trades.quality.providers.toggle', $provider) }}">
                                    @csrf
                                    <button class="btn btn-muted" type="submit">{{ $provider->is_active ? 'Deactivate' : 'Activate' }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No inspection providers yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <strong>Recent sample requests</strong>
            <span class="badge is-gray">Latest {{ $samples->count() }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Sample</th>
                        <th>Product</th>
                        <th>Buyer</th>
                        <th>Supplier</th>
                        <th>Quantity</th>
                        <th>Price</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($samples as $sample)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $sample->number }}</div>
                                <div class="cell-sub">{{ optional($sample->created_at)->format('M j, Y H:i') }}</div>
                            </td>
                            <td class="cell-sub">{{ $sample->product?->title ?? '—' }}</td>
                            <td class="cell-sub">{{ $sample->buyerOrg?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ $sample->supplierOrg?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ number_format((int) $sample->quantity) }} {{ $sample->unit }}</td>
                            <td class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format((int) $sample->sample_price, $sample->currency) }}</td>
                            <td>
                                @php
                                    $sampleBadge = match ($sample->status) {
                                        \App\Modules\Trade\Models\TradeSampleRequest::STATUS_ACCEPTED => 'is-green',
                                        \App\Modules\Trade\Models\TradeSampleRequest::STATUS_REJECTED,
                                        \App\Modules\Trade\Models\TradeSampleRequest::STATUS_CANCELLED => 'is-red',
                                        default => 'is-amber',
                                    };
                                @endphp
                                <span class="badge {{ $sampleBadge }}">{{ ucfirst($sample->status) }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No sample requests yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <strong>Recent inspections</strong>
            <span class="badge is-gray">Latest {{ $inspections->count() }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Inspection</th>
                        <th>Order</th>
                        <th>Provider</th>
                        <th>Scope</th>
                        <th>Scheduled</th>
                        <th>Fee</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($inspections as $inspection)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $inspection->number }}</div>
                                <div class="cell-sub">{{ optional($inspection->created_at)->format('M j, Y H:i') }}</div>
                            </td>
                            <td class="cell-sub">{{ $inspection->order?->number ?? '—' }}</td>
                            <td class="cell-sub">{{ $inspection->provider?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($inspection->scope, 60) }}</td>
                            <td class="cell-sub">{{ optional($inspection->scheduled_at)->format('M j, Y H:i') ?? '—' }}</td>
                            <td class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format((int) $inspection->fee, $inspection->currency) }}</td>
                            <td>
                                <span class="badge {{ $inspection->status === 'passed' ? 'is-green' : ($inspection->status === 'failed' ? 'is-red' : 'is-amber') }}">
                                    {{ ucfirst(str_replace('_', ' ', $inspection->status)) }}
                                </span>
                                @if ($inspection->result)
                                    <div class="cell-sub">{{ ucfirst($inspection->result) }}</div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No inspections yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
