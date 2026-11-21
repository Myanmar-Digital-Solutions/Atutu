@extends('admin.layouts.app')

@section('title', 'Mingalarpar redemption')
@section('heading', 'Mingalarpar')
@section('subheading', 'Coupon redemption detail and event timeline')

@section('content')
    @php
        $currency = \App\Modules\Wallet\Support\Money::label(
            (string) ($redemption->currency ?: config('mingalarpar.currency', 'MMK')),
        );
    @endphp

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Bill amount</span>
            <span class="stat-value">{{ number_format((int) $redemption->bill_amount) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} at the merchant</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Cardholder saved</span>
            <span class="stat-value">{{ number_format((int) $redemption->discount_amount) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} discount applied</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Final amount</span>
            <span class="stat-value">{{ number_format((int) $redemption->final_amount) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} paid by the cardholder</span>
        </div>
        <div class="stat {{ $redemption->status === 'completed' ? 'is-green' : ($redemption->status === 'active' ? 'is-blue' : 'is-amber') }}">
            <span class="stat-label">Status</span>
            <span class="stat-value" style="font-size:20px;">{{ ucfirst($redemption->status) }}</span>
            <span class="stat-hint">{{ $redemption->reference }}</span>
        </div>
    </div>

    @if ($redemption->bill_proof_path || $redemption->bill_reviewed_at)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Bill proof</h2>
                @if ($redemption->status === \App\Modules\Mingalarpar\Models\MarketRedemption::STATUS_PENDING)
                    <span class="badge is-amber">Awaiting approval</span>
                @elseif ($redemption->bill_reviewed_at)
                    <span class="badge {{ $redemption->status === 'completed' ? 'is-green' : 'is-red' }}">
                        {{ $redemption->status === 'completed' ? 'Approved' : 'Rejected' }}
                    </span>
                @endif
            </div>
            <div class="panel-body">
                <div class="grid-2">
                    <div>
                        @if ($proofUrl)
                            <a href="{{ $proofUrl }}" target="_blank" rel="noopener">
                                <img src="{{ $proofUrl }}" alt="Bill proof for {{ $redemption->reference }}" style="display:block;max-width:100%;border-radius:12px;border:1px solid rgba(15,23,42,0.12);">
                            </a>
                            <div class="cell-sub" style="margin-top:8px;">Open the image in a new tab to verify the amount.</div>
                        @else
                            <p class="cell-sub" style="margin:0;">The uploaded bill image is no longer available.</p>
                        @endif
                    </div>
                    <div>
                        <dl class="kv">
                            <dt>Submitted</dt>
                            <dd>{{ $redemption->bill_submitted_at?->format('M j, Y H:i') ?? '—' }}</dd>
                            <dt>Reviewed</dt>
                            <dd>{{ $redemption->bill_reviewed_at?->format('M j, Y H:i') ?? 'Not yet' }}</dd>
                            <dt>Reviewer</dt>
                            <dd>{{ $redemption->billReviewer?->displayName() ?? '—' }}</dd>
                            @if ($redemption->bill_review_note)
                                <dt>Review note</dt>
                                <dd>{{ $redemption->bill_review_note }}</dd>
                            @endif
                        </dl>

                        @if ($redemption->status === \App\Modules\Mingalarpar\Models\MarketRedemption::STATUS_PENDING)
                            <div class="grid-2" style="margin-top:16px;">
                                <form method="POST" action="{{ route('admin.mingalarpar.redemptions.bill.approve', $redemption) }}" onsubmit="return confirm('Approve this bill and credit card savings?');">
                                    @csrf
                                    <div class="field" style="margin-bottom:8px;">
                                        <label for="approve-note">Approval note (optional)</label>
                                        <input class="input" id="approve-note" name="note" type="text" maxlength="255" placeholder="Looks correct">
                                    </div>
                                    <button class="btn btn-success" type="submit">Approve bill</button>
                                </form>
                                <form method="POST" action="{{ route('admin.mingalarpar.redemptions.bill.reject', $redemption) }}" onsubmit="return confirm('Reject this bill? The cardholder can reclaim the coupon.');">
                                    @csrf
                                    <div class="field" style="margin-bottom:8px;">
                                        <label for="reject-note">Reason for rejection</label>
                                        <input class="input @error('note') is-invalid @enderror" id="reject-note" name="note" type="text" maxlength="255" required placeholder="Bill photo is unreadable">
                                        @error('note')<div class="field-error">{{ $message }}</div>@enderror
                                    </div>
                                    <button class="btn btn-danger" type="submit">Reject bill</button>
                                </form>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </section>
    @endif

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Redemption</h2>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.redemptions') }}">All redemptions</a>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Reference</dt>
                    <dd class="mono">{{ $redemption->reference }}</dd>
                    <dt>Cardholder</dt>
                    <dd>
                        {{ $redemption->user?->displayName() ?? 'Deleted member' }}
                        <div class="cell-sub mono">{{ $redemption->user?->phone }}</div>
                    </dd>
                    <dt>Merchant</dt>
                    <dd>
                        @if ($redemption->merchant)
                            <a href="{{ route('admin.mingalarpar.merchants.show', $redemption->merchant) }}">{{ $redemption->merchant->name }}</a>
                        @else
                            —
                        @endif
                    </dd>
                    <dt>Offer</dt>
                    <dd>
                        @if ($redemption->offer)
                            <a href="{{ route('admin.mingalarpar.offers.show', $redemption->offer) }}">{{ $redemption->offer->title }}</a>
                        @else
                            —
                        @endif
                    </dd>
                    <dt>Location</dt>
                    <dd>{{ $redemption->location?->name ?? 'Any branch' }}</dd>
                    <dt>Tier</dt>
                    <dd>{{ $redemption->tier_name ?? '—' }} @if ($redemption->tier_key) <span class="cell-sub mono">({{ $redemption->tier_key }})</span> @endif</dd>
                    <dt>Sequence</dt>
                    <dd>#{{ number_format((int) $redemption->sequence) }}</dd>
                    <dt>Created</dt>
                    <dd>{{ $redemption->created_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Validated</dt>
                    <dd>
                        {{ $redemption->validated_at?->format('M j, Y H:i') ?? 'Not yet' }}
                        @if ($redemption->validator)
                            <div class="cell-sub">by {{ $redemption->validator->displayName() }}</div>
                        @endif
                    </dd>
                    <dt>Completed</dt>
                    <dd>{{ $redemption->completed_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    @if ($redemption->void_reason)
                        <dt>Void reason</dt>
                        <dd>{{ $redemption->void_reason }}</dd>
                    @endif
                </dl>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Coupon</h2>
                <span class="badge {{ match ($redemption->coupon?->status) {
                    'active' => 'is-blue',
                    'used' => 'is-green',
                    'expired' => 'is-amber',
                    'void' => 'is-red',
                    default => 'is-gray',
                } }}">{{ $redemption->coupon?->status ? ucfirst($redemption->coupon->status) : 'None' }}</span>
            </div>
            <div class="panel-body">
                @if ($redemption->coupon)
                    <dl class="kv">
                        <dt>Code</dt>
                        <dd class="mono">{{ $redemption->coupon->code }}</dd>
                        <dt>Status</dt>
                        <dd>{{ ucfirst($redemption->coupon->status) }}</dd>
                        <dt>Expires</dt>
                        <dd>{{ $redemption->coupon->expires_at?->format('M j, Y H:i') ?? '—' }}</dd>
                        <dt>Used</dt>
                        <dd>{{ $redemption->coupon->used_at?->format('M j, Y H:i') ?? 'Not used' }}</dd>
                        <dt>Redemption expires</dt>
                        <dd>{{ $redemption->expires_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    </dl>
                @else
                    <p class="cell-sub" style="margin:0;">No coupon was issued for this redemption.</p>
                @endif

                @if ($redemption->metadata)
                    <div style="margin-top:16px;">
                        <div class="detail-label">Metadata</div>
                        <pre class="mono cell-sub" style="white-space:pre-wrap;margin:6px 0 0;">{{ json_encode($redemption->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                    </div>
                @endif
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Event timeline</h2>
            <span class="badge is-gray">{{ number_format($redemption->events->count()) }} events</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Actor</th>
                        <th>Details</th>
                        <th>When</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($redemption->events as $event)
                        <tr>
                            <td>
                                <span class="badge {{ match ($event->event) {
                                    'completed', 'bill_approved' => 'is-green',
                                    'created', 'validated', 'bill_submitted' => 'is-blue',
                                    'cancelled', 'voided', 'expired', 'bill_rejected' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ \Illuminate\Support\Str::headline($event->event) }}</span>
                            </td>
                            <td class="cell-sub">{{ $event->actor?->displayName() ?? 'System' }}</td>
                            <td class="cell-sub mono" style="max-width:420px;overflow-wrap:anywhere;">
                                {{ $event->metadata ? json_encode($event->metadata, JSON_UNESCAPED_SLASHES) : '—' }}
                            </td>
                            <td class="cell-sub">{{ $event->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No events recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
