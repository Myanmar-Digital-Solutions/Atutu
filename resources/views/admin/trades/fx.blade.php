@extends('admin.layouts.app')

@section('title', 'Trade FX and e-signatures')
@section('heading', 'Trade')
@section('subheading', 'Reference FX rates and electronic signature requests')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active rates</span>
            <span class="stat-value">{{ number_format($stats['active_rates']) }}</span>
            <span class="stat-hint">{{ number_format($stats['pairs']) }} quoted pairs</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Open signatures</span>
            <span class="stat-value">{{ number_format($stats['signatures_open']) }}</span>
            <span class="stat-hint">{{ number_format($stats['signatures_signed']) }} signed lifetime</span>
        </div>
        <div class="stat">
            <span class="stat-label">Webhook</span>
            <span class="stat-value">{{ $stats['webhook_ready'] ? 'Ready' : 'Off' }}</span>
            <span class="stat-hint">{{ $stats['webhook_ready'] ? 'HMAC secret configured' : 'Set ATUTU_TRADE_ESIGN_SECRET' }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Spread guard</span>
            <span class="stat-value">{{ number_format($stats['max_spread_bps']) }} bps</span>
            <span class="stat-hint">{{ implode(', ', $stats['providers']) ?: 'No providers' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <strong>Publish a rate</strong>
                <div class="cell-sub">Rates are minor-unit multipliers for the quoted pair. Publishing deactivates the previous active rate for the same pair.</div>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.trades.fx.store') }}" style="padding:1rem">
            @csrf
            <div class="filters">
                <input class="input" type="text" name="base_currency" placeholder="USD" maxlength="3" required value="{{ old('base_currency') }}">
                <input class="input" type="text" name="quote_currency" placeholder="MMK" maxlength="3" required value="{{ old('quote_currency') }}">
                <input class="input" type="number" step="0.00000001" min="0" name="rate" placeholder="Rate" required value="{{ old('rate') }}">
                <input class="input" type="text" name="source" placeholder="Source" maxlength="80" value="{{ old('source', 'manual') }}">
                <input class="input" type="datetime-local" name="effective_at" value="{{ old('effective_at') }}">
                <input class="input" type="datetime-local" name="expires_at" value="{{ old('expires_at') }}">
                <button class="btn" type="submit">Publish rate</button>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Pair</th>
                        <th>Rate</th>
                        <th>Source</th>
                        <th>Effective</th>
                        <th>Expires</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rates as $rate)
                        <tr>
                            <td class="cell-main">{{ $rate->base_currency }}/{{ $rate->quote_currency }}</td>
                            <td class="cell-sub">{{ rtrim(rtrim(number_format((float) $rate->rate, 8, '.', ''), '0'), '.') }}</td>
                            <td class="cell-sub">{{ $rate->source }}</td>
                            <td class="cell-sub">{{ optional($rate->effective_at)->format('M j, Y H:i') ?? '—' }}</td>
                            <td class="cell-sub">{{ optional($rate->expires_at)->format('M j, Y H:i') ?? '—' }}</td>
                            <td>
                                <span class="badge {{ $rate->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $rate->is_active ? 'Active' : 'Inactive' }}
                                </span>
                            </td>
                            <td>
                                @if ($rate->is_active)
                                    <form method="POST" action="{{ route('admin.trades.fx.deactivate', $rate) }}">
                                        @csrf
                                        <button class="btn btn-muted" type="submit">Deactivate</button>
                                    </form>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No exchange rates published yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <strong>Recent signature requests</strong>
            <span class="badge is-gray">Latest {{ $signatures->count() }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Contract</th>
                        <th>Provider</th>
                        <th>Signer org</th>
                        <th>Signer</th>
                        <th>Signed</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($signatures as $signature)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $signature->provider_reference ?? '#'.$signature->id }}</div>
                                <div class="cell-sub">{{ optional($signature->created_at)->format('M j, Y H:i') }}</div>
                            </td>
                            <td class="cell-sub">{{ $signature->contract?->number ?? '—' }}</td>
                            <td class="cell-sub">{{ str_replace('_', ' ', $signature->provider) }}</td>
                            <td class="cell-sub">{{ $signature->signerOrg?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ $signature->signerUser?->displayName() ?? '—' }}</td>
                            <td class="cell-sub">{{ optional($signature->signed_at)->format('M j, Y H:i') ?? '—' }}</td>
                            <td>
                                @php
                                    $signatureBadge = match ($signature->status) {
                                        \App\Modules\Trade\Models\TradeSignatureRequest::STATUS_SIGNED => 'is-green',
                                        \App\Modules\Trade\Models\TradeSignatureRequest::STATUS_DECLINED,
                                        \App\Modules\Trade\Models\TradeSignatureRequest::STATUS_FAILED => 'is-red',
                                        default => 'is-amber',
                                    };
                                @endphp
                                <span class="badge {{ $signatureBadge }}">{{ ucfirst($signature->status) }}</span>
                                @if ($signature->error_message)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($signature->error_message, 60) }}</div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No e-signature requests yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
